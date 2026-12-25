<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Scholarly\Publications;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Statamic\Contracts\Auth\User;
use Statamic\Entries\Entry as StoredEntry;
use Statamic\Facades\Entry;

/**
 * The publications a verifier may decide on, and the decision itself.
 *
 * A user may decide on a publication when one of the researchers it is linked to
 * names that user as `scholarly_verifier`; a super user may decide on all of
 * them. A decision records who made it and when, and is refused whole when the
 * user may not decide on any one publication of the batch.
 */
final class ReviewQueue
{
    /**
     * Whether a user may approve or reject a publication.
     *
     * @param  User  $user  The acting user.
     * @param  StoredEntry  $publication  The publication.
     * @return bool True for a super user, or when a linked researcher's verifier is the user.
     */
    public function canVerify(User $user, StoredEntry $publication): bool
    {
        // A super user may decide on every publication
        if ($user->isSuper()) {
            return true;
        }

        // Otherwise a linked researcher must name the user as verifier
        $userId = self::userId($user);
        foreach (self::strings($publication->get('researchers')) as $researcherId) {
            $researcher = Entry::find($researcherId);
            if ($researcher instanceof StoredEntry && in_array($userId, self::strings($researcher->get('scholarly_verifier')), true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The candidate publications a user may decide on.
     *
     * @param  User  $user  The user.
     * @return Collection<int, StoredEntry> The candidates, in storage order.
     */
    public function candidatesFor(User $user): Collection
    {
        // Keep the candidates the user may decide on
        $candidates = [];
        foreach (Entry::whereCollection(PublicationRepository::COLLECTION) as $publication) {
            if ($publication instanceof StoredEntry
                && $publication->get('verification_status') === VerificationStatus::Candidate->value
                && $this->canVerify($user, $publication)) {
                $candidates[] = $publication;
            }
        }

        return collect($candidates);
    }

    /**
     * Approve or reject publications on behalf of a user.
     *
     * @param  User  $user  The acting user, recorded as `verified_by`.
     * @param  iterable<mixed>  $publications  The publications to decide on; anything that is not a stored publication is refused.
     * @param  VerificationStatus  $status  Approved or rejected.
     * @return int The number of publications decided.
     *
     * @throws InvalidArgumentException When the status is a candidate, or an item is not a stored publication.
     * @throws AuthorizationException When the user may not decide on one of the publications, in which case none is changed.
     */
    public function decide(User $user, iterable $publications, VerificationStatus $status): int
    {
        // A decision is an approval or a rejection, never a return to candidate
        if ($status === VerificationStatus::Candidate) {
            throw new InvalidArgumentException('A verifier approves or rejects a publication; it cannot be set back to a candidate.');
        }

        // Refuse the whole batch before changing any publication
        $batch = [];
        foreach ($publications as $publication) {
            if (! $publication instanceof StoredEntry) {
                throw new InvalidArgumentException('Only stored publications can be approved or rejected.');
            }

            if (! $this->canVerify($user, $publication)) {
                throw new AuthorizationException(sprintf('You may not decide on "%s": you are not the verifier of any of its researchers.', self::title($publication)));
            }

            $batch[] = $publication;
        }

        // Record the verdict, who gave it and when
        foreach ($batch as $publication) {
            $publication->set('verification_status', $status->value);
            $publication->set('verified_by', self::userId($user));
            $publication->set('verified_at', now()->format('Y-m-d H:i'));
            $publication->save();
        }

        return count($batch);
    }

    /**
     * A user's id.
     *
     * @param  User  $user  The user.
     * @return ?string The id, or null when the user has none.
     */
    private static function userId(User $user): ?string
    {
        $id = $user->getAuthIdentifier();

        return is_string($id) ? $id : null;
    }

    /**
     * A publication's title, for a message.
     *
     * @param  StoredEntry  $publication  The publication.
     * @return string The title, or the id when it has none.
     */
    private static function title(StoredEntry $publication): string
    {
        $title = $publication->get('title');

        $id = $publication->id();

        return is_string($title) ? $title : (is_string($id) ? $id : 'a publication');
    }

    /**
     * Read a stored value as a list of strings.
     *
     * @param  mixed  $value  A single id or a list of ids.
     * @return list<string> The string items.
     */
    private static function strings(mixed $value): array
    {
        $items = is_array($value) ? $value : [$value];

        return array_values(array_filter($items, is_string(...)));
    }
}
