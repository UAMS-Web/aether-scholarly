<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Scholarly\Actions;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use RuntimeException;
use Statamic\Actions\Action;
use Statamic\Contracts\Auth\User as UserContract;
use Statamic\Entries\Entry as StoredEntry;
use Statamic\Facades\User;
use Statamic\Support\Arr;
use UAMSWeb\Aether\Scholarly\Publications\PublicationRepository;
use UAMSWeb\Aether\Scholarly\Publications\ReviewQueue;
use UAMSWeb\Aether\Scholarly\Publications\VerificationStatus;

/**
 * The shared behavior of the approve and reject listing actions.
 *
 * An action appears on a publication in the collection listing, for one entry or
 * a selection, and is authorized per entry through `ReviewQueue::canVerify()`.
 */
abstract class DecidePublications extends Action
{
    /**
     * The verdict the action records.
     *
     * @return VerificationStatus Approved or rejected.
     */
    abstract protected function status(): VerificationStatus;

    /**
     * Show the action on a publication in the listing.
     *
     * @param  mixed  $item  The listed item.
     * @return bool True for a publication entry.
     */
    public function visibleTo($item)
    {
        return is_array($this->context) && Arr::get($this->context, 'view') === 'list' && self::isPublication($item);
    }

    /**
     * Show the action for a selection made only of publications.
     *
     * @param  mixed  $items  The selected items.
     * @return bool True when every item is a publication entry.
     */
    public function visibleToBulk($items)
    {
        return $items instanceof Collection && $items->isNotEmpty() && $items->every(self::isPublication(...));
    }

    /**
     * Whether the user may decide on a publication.
     *
     * @param  mixed  $user  The acting user.
     * @param  mixed  $item  The publication.
     * @return bool True when the user is its verifier or a super user.
     */
    public function authorize($user, $item)
    {
        return $user instanceof UserContract && $item instanceof StoredEntry && (new ReviewQueue)->canVerify($user, $item);
    }

    /**
     * Record the verdict on the selected publications.
     *
     * @param  mixed  $items  The selected publications.
     * @param  mixed  $values  The submitted values, of which the action has none.
     * @return string The message shown in the Control Panel.
     *
     * @throws RuntimeException When nobody is signed in, or the user may not decide on a publication.
     */
    public function run($items, $values)
    {
        // Refuse a call with no signed-in user, which the Control Panel never makes
        $user = User::current();
        if (! $user instanceof UserContract) {
            throw new RuntimeException('Sign in to approve or reject publications.');
        }

        // Record the verdict, turning a refusal into the message the Control Panel shows
        try {
            $count = (new ReviewQueue)->decide($user, $items instanceof Collection ? $items->all() : [], $this->status());
        } catch (AuthorizationException $authorizationException) {
            throw new RuntimeException($authorizationException->getMessage(), 0, $authorizationException);
        }

        return $count === 1 ? 'Publication '.$this->status()->value : $count.' publications '.$this->status()->value;
    }

    /**
     * Whether an item is a stored publication.
     *
     * @param  mixed  $item  The item.
     * @return bool True for an entry in the publications collection.
     */
    private static function isPublication(mixed $item): bool
    {
        return $item instanceof StoredEntry && $item->collectionHandle() === PublicationRepository::COLLECTION;
    }
}
