<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Scholarly\Http\Controllers;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Statamic\Contracts\Auth\User as UserContract;
use Statamic\Entries\Entry as StoredEntry;
use Statamic\Facades\Entry;
use Statamic\Facades\User;
use Statamic\Http\Controllers\CP\CpController;
use UAMSWeb\Aether\Scholarly\Publications\PublicationRepository;
use UAMSWeb\Aether\Scholarly\Publications\ReviewQueue;
use UAMSWeb\Aether\Scholarly\Publications\VerificationStatus;

/**
 * The Control Panel page where a verifier works through the candidates they may decide on.
 *
 * The page lists `ReviewQueue::candidatesFor()` for the signed-in user, so a verifier needs no view
 * permission on the publications collection and sees no one else's candidates; a super user sees all.
 * A verdict goes through `ReviewQueue::decide()`, which refuses a whole batch the user may not decide.
 */
final class ReviewController extends CpController
{
    /**
     * Show the page.
     *
     * @return Response The page with the user's candidates.
     */
    public function index(): Response
    {
        $user = User::current();
        $rows = $user instanceof UserContract
            ? (new ReviewQueue)->candidatesFor($user)->map(self::row(...))->values()->all()
            : [];

        $decide = cp_route('scholarly.review.decide');

        return Inertia::render('scholarly::ReviewQueue', [
            'candidates' => $rows,
            'decideUrl' => is_string($decide) ? $decide : '',
        ]);
    }

    /**
     * Approve or reject the posted publications.
     *
     * @param  Request  $request  The request, with `status` and `ids`.
     * @return JsonResponse The number decided, or a refusal message with status 403, or 422 for a bad request.
     */
    public function decide(Request $request): JsonResponse
    {
        // Read the verdict and the ids, refusing anything else
        $status = VerificationStatus::tryFrom(is_string($request->input('status')) ? $request->input('status') : '');
        $ids = $request->input('ids');
        if (! in_array($status, [VerificationStatus::Approved, VerificationStatus::Rejected], true) || ! is_array($ids) || $ids === []) {
            return response()->json(['message' => 'Choose approve or reject, and at least one publication.'], 422);
        }

        // Look up each publication; an unknown id or one outside the publications collection is a bad request
        $publications = [];
        foreach ($ids as $id) {
            $publication = is_string($id) ? Entry::find($id) : null;
            if (! $publication instanceof StoredEntry || $publication->collectionHandle() !== PublicationRepository::COLLECTION) {
                return response()->json(['message' => 'One of the selected publications no longer exists.'], 422);
            }

            $publications[] = $publication;
        }

        // Record the verdict, or hand back the refusal
        $user = User::current();
        if (! $user instanceof UserContract) {
            return response()->json(['message' => 'Sign in to approve or reject publications.'], 403);
        }

        try {
            $decided = (new ReviewQueue)->decide($user, $publications, $status);
        } catch (AuthorizationException $authorizationException) {
            return response()->json(['message' => $authorizationException->getMessage()], 403);
        }

        return response()->json(['decided' => $decided]);
    }

    /**
     * One publication as the page shows it.
     *
     * @param  StoredEntry  $publication  The publication.
     * @return array{id: ?string, title: string, journal: ?string, date: ?string, authors: string, score: ?float, links: list<array{label: string, url: string}>} The row.
     */
    private static function row(StoredEntry $publication): array
    {
        // Join the authors' names
        $names = [];
        $authors = $publication->get('authors');
        foreach (is_array($authors) ? $authors : [] as $author) {
            $name = is_array($author) ? ($author['name'] ?? null) : null;
            if (is_string($name) && $name !== '') {
                $names[] = $name;
            }
        }

        // Keep the links that have an address
        $links = [];
        $urls = $publication->get('external_urls');
        foreach (is_array($urls) ? $urls : [] as $link) {
            $url = is_array($link) ? ($link['url'] ?? null) : null;
            $label = is_array($link) ? ($link['label'] ?? null) : null;
            if (is_string($url) && preg_match('#^https?://#i', $url) === 1) {
                $links[] = ['label' => is_string($label) && $label !== '' ? $label : $url, 'url' => $url];
            }
        }

        $id = $publication->id();
        $title = $publication->get('title');
        $journal = $publication->get('journal');
        $date = $publication->get('publication_date');
        $score = $publication->get('confidence_score');

        return [
            'id' => is_string($id) ? $id : null,
            'title' => is_string($title) ? $title : 'Untitled',
            'journal' => is_string($journal) ? $journal : null,
            'date' => is_string($date) ? substr($date, 0, 10) : null,
            'authors' => implode(', ', $names),
            'score' => is_float($score) || is_int($score) ? (float) $score : null,
            'links' => $links,
        ];
    }
}
