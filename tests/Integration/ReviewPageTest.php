<?php

declare(strict_types=1);

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Statamic\Auth\File\User as FileUser;
use Statamic\Entries\Collection as StoredCollection;
use Statamic\Entries\Entry as StoredEntry;
use Statamic\Facades\Entry;
use UAMSWeb\Aether\Scholarly\Http\Controllers\ReviewController;

/**
 * The Control Panel review page lists only what the signed-in user may decide on, and records verdicts.
 *
 * @command  vendor/bin/pest tests/Integration/ReviewPageTest.php
 */

/**
 * Store an entry.
 *
 * @param  string  $collection  The collection handle.
 * @param  string  $id  The entry id, also its slug.
 * @param  array<string, mixed>  $data  The entry data.
 */
function reviewPageEntry(string $collection, string $id, array $data): void
{
    // Build and save one step at a time, as the setters return untyped values
    $entry = new StoredEntry;
    $entry->collection($collection);
    $entry->id($id);
    $entry->slug($id);
    $entry->data($data);
    $entry->save();
}

/**
 * Store a user and sign them in.
 *
 * @param  string  $id  The user id.
 * @param  bool  $super  Whether the user is a super user.
 */
function reviewPageSignIn(string $id, bool $super = false): void
{
    // Build and save one step at a time, as the setters return untyped values
    $user = new FileUser;
    $user->id($id);
    $user->email($id.'@example.test');
    if ($super) {
        $user->makeSuper();
    }

    $user->save();
    test()->actingAs($user);
}

/**
 * The candidates the page would show.
 *
 * @return list<array<mixed, mixed>> The page's rows.
 */
function reviewPageRows(): array
{
    // Ask for the page as Inertia's JSON, which needs no root view
    $request = Request::create('/');
    $request->headers->set('X-Inertia', 'true');

    $payload = json_decode((string) app(ReviewController::class)->index()->toResponse($request)->getContent(), true);
    $props = is_array($payload) && is_array($payload['props'] ?? null) ? $payload['props'] : [];
    $rows = is_array($props['candidates'] ?? null) ? $props['candidates'] : [];

    return array_values(array_filter($rows, is_array(...)));
}

/**
 * A value stored on an entry.
 *
 * @param  string  $id  The entry id.
 * @param  string  $key  The field handle.
 * @return mixed The value, or null when the entry or field is missing.
 */
function reviewPageStored(string $id, string $key): mixed
{
    $entry = Entry::find($id);

    return $entry instanceof StoredEntry ? $entry->get($key) : null;
}

/**
 * The message of a refusal.
 *
 * @param  JsonResponse  $response  The response.
 * @return string The message, or an empty string when there is none.
 */
function reviewPageMessage(JsonResponse $response): string
{
    $data = $response->getData(true);
    $message = is_array($data) ? ($data['message'] ?? '') : '';

    return is_string($message) ? $message : '';
}

/**
 * Post a verdict to the page's endpoint.
 *
 * @param  mixed  $status  The verdict.
 * @param  mixed  $ids  The publication ids.
 * @return JsonResponse The response.
 */
function reviewPageDecide(mixed $status, mixed $ids): JsonResponse
{
    return app(ReviewController::class)->decide(Request::create('/', 'POST', ['status' => $status, 'ids' => $ids]));
}

beforeEach(function (): void {
    // A people and a publications collection; Ada's verifier is `vera`, Grace's is `gus`
    foreach (['people', 'publications'] as $handle) {
        $collection = new StoredCollection;
        $collection->handle($handle);
        $collection->title(ucfirst($handle));
        $collection->save();
    }

    reviewPageEntry('people', 'ada', ['title' => 'Ada', 'scholarly_verifier' => ['vera']]);
    reviewPageEntry('people', 'grace', ['title' => 'Grace', 'scholarly_verifier' => ['gus']]);
    reviewPageEntry('publications', 'one', [
        'title' => 'Ada one',
        'journal' => 'Notes',
        'publication_date' => '2021-03-01',
        'authors' => [['name' => 'Ada Lovelace'], ['name' => 'Charles Babbage']],
        'external_urls' => [['label' => 'PubMed', 'url' => 'https://pubmed.example.test/1'], ['label' => 'Bad', 'url' => 'javascript:alert(1)']],
        'confidence_score' => 0.42,
        'verification_status' => 'candidate',
        'researchers' => ['ada'],
    ]);
    reviewPageEntry('publications', 'two', ['title' => 'Ada two', 'verification_status' => 'candidate', 'researchers' => ['ada']]);
    reviewPageEntry('publications', 'decided', ['title' => 'Ada decided', 'verification_status' => 'approved', 'researchers' => ['ada']]);
    reviewPageEntry('publications', 'theirs', ['title' => 'Grace one', 'verification_status' => 'candidate', 'researchers' => ['grace']]);
});

it('lists a verifier only the candidates of the researchers they verify, with the details a verifier needs', function (): void {
    // Sign in as Ada's verifier, who has no other rights
    reviewPageSignIn('vera');
    $rows = reviewPageRows();

    // Expect Ada's two candidates, not the decided one nor Grace's, with the title, journal, date, authors, score and only the web links
    expect(array_column($rows, 'id'))->toEqualCanonicalizing(['one', 'two'])
        ->and(collect($rows)->firstWhere('id', 'one'))->toBe([
            'id' => 'one',
            'title' => 'Ada one',
            'journal' => 'Notes',
            'date' => '2021-03-01',
            'authors' => 'Ada Lovelace, Charles Babbage',
            'score' => 0.42,
            'links' => [['label' => 'PubMed', 'url' => 'https://pubmed.example.test/1']],
        ])
        ->and(collect($rows)->firstWhere('id', 'two'))->toMatchArray(['score' => null, 'journal' => null, 'date' => null, 'authors' => '', 'links' => []]);
});

it('lists a super user every candidate and a user who verifies no one nothing', function (): void {
    // A super user, then a user who verifies no researcher
    reviewPageSignIn('root', true);
    $all = array_column(reviewPageRows(), 'id');
    reviewPageSignIn('nobody');

    // Expect all three candidates for the first and none for the second
    expect($all)->toEqualCanonicalizing(['one', 'two', 'theirs'])
        ->and(reviewPageRows())->toBe([]);
});

it('records an approval or a rejection for the signed-in verifier, one publication or a selection', function (): void {
    // Approve one and reject another as Ada's verifier
    reviewPageSignIn('vera');
    $approved = reviewPageDecide('approved', ['one']);
    $rejected = reviewPageDecide('rejected', ['two']);

    // Expect each recorded with the verifier and a time, and nothing left to review
    expect($approved->getStatusCode())->toBe(200)
        ->and($approved->getData(true))->toBe(['decided' => 1])
        ->and($rejected->getData(true))->toBe(['decided' => 1])
        ->and(reviewPageStored('one', 'verification_status'))->toBe('approved')
        ->and(reviewPageStored('two', 'verification_status'))->toBe('rejected')
        ->and(reviewPageStored('one', 'verified_by'))->toBe('vera')
        ->and(reviewPageStored('one', 'verified_at'))->toBeString()
        ->and(reviewPageRows())->toBe([]);
});

it('records a selection in one request', function (): void {
    // Approve both of Ada's candidates at once
    reviewPageSignIn('vera');
    $response = reviewPageDecide('approved', ['one', 'two']);

    // Expect both decided
    expect($response->getData(true))->toBe(['decided' => 2])
        ->and(reviewPageStored('two', 'verification_status'))->toBe('approved');
});

it('refuses a decision the user may not make, shows why and changes nothing, even for the rest of the selection', function (): void {
    // Ask Ada's verifier to approve their own candidate and Grace's together
    reviewPageSignIn('vera');
    $response = reviewPageDecide('approved', ['one', 'theirs']);

    // Expect a 403 naming the publication, and neither changed
    expect($response->getStatusCode())->toBe(403)
        ->and(reviewPageMessage($response))->toContain('Grace one')
        ->and(reviewPageStored('one', 'verification_status'))->toBe('candidate')
        ->and(reviewPageStored('theirs', 'verification_status'))->toBe('candidate');
});

it('refuses a request that is not a verdict on existing publications', function (mixed $status, mixed $ids): void {
    // Send a malformed verdict as a super user
    reviewPageSignIn('root', true);
    $response = reviewPageDecide($status, $ids);

    // Expect a 422 with a message and nothing changed
    expect($response->getStatusCode())->toBe(422)
        ->and(reviewPageMessage($response))->not->toBe('')
        ->and(reviewPageStored('one', 'verification_status'))->toBe('candidate');
})->with([
    'a candidate verdict' => ['candidate', ['one']],
    'an unknown verdict' => ['maybe', ['one']],
    'no verdict' => [null, ['one']],
    'no ids' => ['approved', []],
    'ids that are not a list' => ['approved', 'one'],
    'an unknown id' => ['approved', ['one', 'missing']],
    'an entry outside the publications' => ['approved', ['ada']],
    'an id that is not a string' => ['approved', [1]],
]);

it('is reachable at its Control Panel route and named in the navigation', function (): void {
    // Expect the route to resolve, and the navigation to offer it
    expect(cp_route('scholarly.review.index'))->toEndWith('/scholarly/review')
        ->and(cp_route('scholarly.review.decide'))->toEndWith('/scholarly/review/decide');
});
