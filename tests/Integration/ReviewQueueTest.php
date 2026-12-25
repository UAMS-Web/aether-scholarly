<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Statamic\Auth\File\User as FileUser;
use Statamic\Contracts\Auth\User as UserContract;
use Statamic\Entries\Collection as StoredCollection;
use Statamic\Entries\Entry as StoredEntry;
use Statamic\Facades\Entry;
use Statamic\Stache\Query\EntryQueryBuilder;
use UAMSWeb\Aether\Scholarly\Actions\ApprovePublications;
use UAMSWeb\Aether\Scholarly\Actions\RejectPublications;
use UAMSWeb\Aether\Scholarly\Publications\PublicationWriter;
use UAMSWeb\Aether\Scholarly\Publications\ReviewQueue;
use UAMSWeb\Aether\Scholarly\Publications\VerificationStatus;
use UAMSWeb\Aether\Scholarly\Publications\WorkRecord;
use UAMSWeb\Aether\Scholarly\Scopes\AwaitingMyReview;
use UAMSWeb\Aether\Scholarly\ServiceProvider;

/**
 * A verifier approves or rejects candidate publications, and only their own.
 *
 * @command  vendor/bin/pest tests/Integration/ReviewQueueTest.php
 */

/**
 * Store a collection.
 *
 * @param  string  $handle  The collection handle.
 */
function reviewCollection(string $handle): void
{
    // Build and save one step at a time, as the setters return untyped values
    $collection = new StoredCollection;
    $collection->handle($handle);
    $collection->title(ucfirst($handle));
    $collection->save();
}

/**
 * Store an entry and return it.
 *
 * @param  string  $collection  The collection handle.
 * @param  string  $id  The entry id, also its slug.
 * @param  array<string, mixed>  $data  The entry data.
 * @return StoredEntry The saved entry.
 */
function reviewEntry(string $collection, string $id, array $data): StoredEntry
{
    // Build and save one step at a time, as the setters return untyped values
    $entry = new StoredEntry;
    $entry->collection($collection);
    $entry->id($id);
    $entry->slug($id);
    $entry->data($data);
    $entry->save();

    return $entry;
}

/**
 * Store a user.
 *
 * @param  string  $id  The user id.
 * @param  bool  $super  Whether the user is a super user.
 * @return FileUser The saved user.
 */
function reviewUser(string $id, bool $super = false): FileUser
{
    // Build and save one step at a time, as the setters return untyped values
    $user = new FileUser;
    $user->id($id);
    $user->email($id.'@example.test');
    if ($super) {
        $user->makeSuper();
    }

    $user->save();

    return $user;
}

/**
 * Read a stored entry by an id a dataset supplies.
 *
 * @param  mixed  $id  The entry id.
 * @return StoredEntry The entry.
 */
function reviewStoredAny(mixed $id): StoredEntry
{
    // Reject an id that is not a string, which a dataset could supply by mistake
    return reviewStored(is_string($id) ? $id : throw new RuntimeException('A dataset supplied an id that is not a string.'));
}

/**
 * Start an entry query over the publications collection.
 *
 * @return EntryQueryBuilder The query.
 */
function reviewQuery(): EntryQueryBuilder
{
    // Narrow the contract to the Stache builder, which the filter also requires
    $query = Entry::query();
    if (! $query instanceof EntryQueryBuilder) {
        throw new RuntimeException('The entry query is not a Stache query builder.');
    }

    $query->where('collection', 'publications');

    return $query;
}

/**
 * The ids a query returns.
 *
 * @param  EntryQueryBuilder  $query  The query.
 * @return list<string> The ids, in result order.
 */
function reviewResultIds(EntryQueryBuilder $query): array
{
    // Collect the id of each stored entry
    $ids = [];
    $results = $query->get();
    foreach (is_iterable($results) ? $results : [] as $entry) {
        if ($entry instanceof StoredEntry && is_string($entry->id())) {
            $ids[] = $entry->id();
        }
    }

    return $ids;
}

/**
 * Read a stored publication.
 *
 * @param  string  $id  The entry id.
 * @return StoredEntry The entry.
 */
function reviewStored(string $id): StoredEntry
{
    // Fail the test with a clear message when the entry is missing
    $entry = Entry::find($id);

    return $entry instanceof StoredEntry ? $entry : throw new RuntimeException("Missing entry {$id}.");
}

beforeEach(function (): void {
    // Two researchers with different verifiers, publications for each, and a publication shared by both
    reviewCollection('people');
    reviewCollection('publications');
    reviewEntry('people', 'ada', ['title' => 'Ada', 'scholarly_verifier' => 'vera']);
    reviewEntry('people', 'grace', ['title' => 'Grace', 'scholarly_verifier' => 'victor']);
    reviewEntry('publications', 'pub-ada', ['title' => 'Ada paper', 'researchers' => ['ada'], 'verification_status' => 'candidate']);
    reviewEntry('publications', 'pub-grace', ['title' => 'Grace paper', 'researchers' => ['grace'], 'verification_status' => 'candidate']);
    reviewEntry('publications', 'pub-both', ['title' => 'Shared paper', 'researchers' => ['ada', 'grace'], 'verification_status' => 'candidate']);
    reviewEntry('publications', 'pub-done', ['title' => 'Decided paper', 'researchers' => ['ada'], 'verification_status' => 'approved']);
    $this->vera = reviewUser('vera');
    $this->victor = reviewUser('victor');
    $this->outsider = reviewUser('outsider');
    $this->root = reviewUser('root', true);
});

it('lists only the candidates the user is the verifier of', function (): void {
    // Expect each verifier to see their own researcher's candidates, including the shared one, and no approved publication
    $titles = static fn (UserContract $user): array => (new ReviewQueue)->candidatesFor($user)->map(static fn (StoredEntry $entry): mixed => $entry->get('title'))->sort()->values()->all();

    expect($titles($this->vera))->toBe(['Ada paper', 'Shared paper'])
        ->and($titles($this->victor))->toBe(['Grace paper', 'Shared paper'])
        ->and($titles($this->outsider))->toBe([]);
});

it('lists every candidate for a super user', function (): void {
    // Expect all three candidates and no approved publication
    expect((new ReviewQueue)->candidatesFor($this->root))->toHaveCount(3);
});

it('records the status, the acting user and the time, for one and for several publications', function (VerificationStatus $status, array $ids): void {
    // Decide on the publications
    $count = (new ReviewQueue)->decide($this->vera, array_map(reviewStoredAny(...), $ids), $status);

    // Expect each to carry the verdict, the verifier's id and a timestamp
    expect($count)->toBe(count($ids));
    foreach ($ids as $id) {
        expect(reviewStoredAny($id)->get('verification_status'))->toBe($status->value)
            ->and(reviewStoredAny($id)->get('verified_by'))->toBe('vera')
            ->and(reviewStoredAny($id)->get('verified_at'))->toMatch('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/');
    }
})->with([
    'approve one' => [VerificationStatus::Approved, ['pub-ada']],
    'reject one' => [VerificationStatus::Rejected, ['pub-ada']],
    'approve several' => [VerificationStatus::Approved, ['pub-ada', 'pub-both']],
    'reject several' => [VerificationStatus::Rejected, ['pub-ada', 'pub-both']],
]);

it('refuses a user who is not the verifier, and changes nothing', function (): void {
    // Try to decide on a publication of another verifier's researcher, alongside one the user may decide on
    $attempt = fn (): int => (new ReviewQueue)->decide($this->vera, [reviewStored('pub-ada'), reviewStored('pub-grace')], VerificationStatus::Approved);

    // Expect a refusal naming the publication, and the allowed one left a candidate too
    expect($attempt)->toThrow(AuthorizationException::class, '"Grace paper"');
    expect(reviewStored('pub-ada')->get('verification_status'))->toBe('candidate')
        ->and(reviewStored('pub-grace')->get('verification_status'))->toBe('candidate')
        ->and(reviewStored('pub-grace')->get('verified_by'))->toBeNull();
});

it('lets a super user decide on any publication', function (): void {
    // Approve a publication the super user is not the verifier of
    (new ReviewQueue)->decide($this->root, [reviewStored('pub-grace')], VerificationStatus::Approved);

    // Expect the verdict and the super user recorded
    expect(reviewStored('pub-grace')->get('verification_status'))->toBe('approved')
        ->and(reviewStored('pub-grace')->get('verified_by'))->toBe('root');
});

it('does not decide a publication whose researcher is missing or has no verifier', function (): void {
    // Link a publication to a researcher that does not exist and one with no verifier
    reviewEntry('people', 'unowned', ['title' => 'Unowned']);
    reviewEntry('publications', 'pub-orphan', ['title' => 'Orphan paper', 'researchers' => ['gone', 'unowned'], 'verification_status' => 'candidate']);

    // Expect a verifier to be refused, and the publication to be absent from their queue
    expect((new ReviewQueue)->canVerify($this->vera, reviewStored('pub-orphan')))->toBeFalse()
        ->and((new ReviewQueue)->candidatesFor($this->vera)->map(static fn (StoredEntry $entry): mixed => $entry->id())->all())->not->toContain('pub-orphan');
});

it('reads a verifier stored as a list', function (): void {
    // Store the verifier the way a multi-user field would
    reviewEntry('people', 'listed', ['title' => 'Listed', 'scholarly_verifier' => ['vera']]);
    reviewEntry('publications', 'pub-listed', ['title' => 'Listed paper', 'researchers' => ['listed'], 'verification_status' => 'candidate']);

    // Expect the verifier to be recognized
    expect((new ReviewQueue)->canVerify($this->vera, reviewStored('pub-listed')))->toBeTrue();
});

it('refuses to set a publication back to a candidate', function (): void {
    // Expect the refusal, and the publication untouched
    expect(fn (): int => (new ReviewQueue)->decide($this->vera, [reviewStored('pub-ada')], VerificationStatus::Candidate))
        ->toThrow(InvalidArgumentException::class, 'cannot be set back to a candidate');
    expect(reviewStored('pub-ada')->get('verified_by'))->toBeNull();
});

it('keeps a rejected publication rejected when a fetch finds it again', function (): void {
    // Store a publication from a fetch, and reject it
    $writer = app(PublicationWriter::class);
    $writer->store(new WorkRecord('Resubmitted paper', '77000001', null, null, null), 'orcid', 'ada');

    $publication = null;
    foreach (Entry::whereCollection('publications') as $candidate) {
        if ($candidate instanceof StoredEntry && $candidate->get('pmid') === '77000001') {
            $publication = $candidate;
        }
    }

    expect($publication)->toBeInstanceOf(StoredEntry::class);
    (new ReviewQueue)->decide($this->vera, [$publication], VerificationStatus::Rejected);
    $publicationId = $publication instanceof StoredEntry && is_string($publication->id()) ? $publication->id() : '';

    // Find it again from another source
    $result = $writer->store(new WorkRecord('Resubmitted paper', '77000001', null, null, null), 'pubmed', 'ada');

    // Expect the source to be added and the verdict to stand
    expect($result)->toBe(PublicationWriter::UPDATED)
        ->and(reviewStored($publicationId)->get('verification_status'))->toBe('rejected')
        ->and(reviewStored($publicationId)->get('verified_by'))->toBe('vera');
});

it('shows the actions on a publication in the listing only', function (): void {
    // Build the actions in the listing context
    $approve = new ApprovePublications;
    $approve->context(['view' => 'list']);

    $editing = new ApprovePublications;
    $editing->context(['view' => 'editing']);

    // Expect them on a publication, and not on a researcher, on a mixed selection or off the listing
    expect($approve->visibleTo(reviewStored('pub-ada')))->toBeTrue()
        ->and($approve->visibleTo(reviewStored('ada')))->toBeFalse()
        ->and($approve->visibleToBulk(collect([reviewStored('pub-ada'), reviewStored('pub-grace')])))->toBeTrue()
        ->and($approve->visibleToBulk(collect([reviewStored('pub-ada'), reviewStored('ada')])))->toBeFalse()
        ->and($approve->visibleToBulk(new Collection))->toBeFalse()
        ->and($editing->visibleTo(reviewStored('pub-ada')))->toBeFalse();
});

it('authorizes the actions per publication through the verifier check', function (): void {
    // Check the authorization of an approve action
    $action = new ApprovePublications;

    // Expect the verifier and a super user allowed, and another user, a non-user and a non-publication refused
    expect($action->authorize($this->vera, reviewStored('pub-ada')))->toBeTrue()
        ->and($action->authorize($this->root, reviewStored('pub-ada')))->toBeTrue()
        ->and($action->authorize($this->outsider, reviewStored('pub-ada')))->toBeFalse()
        ->and($action->authorize(null, reviewStored('pub-ada')))->toBeFalse()
        ->and($action->authorize($this->vera, 'pub-ada'))->toBeFalse();
});

it('runs the approve and reject actions as the signed-in user', function (string $class, string $status, string $message): void {
    // Run the action for a selection, signed in as the verifier
    $this->actingAs($this->vera);
    $action = $class === ApprovePublications::class ? new ApprovePublications : new RejectPublications;
    $result = $action->run(collect([reviewStored('pub-ada'), reviewStored('pub-both')]), []);

    // Expect the verdict recorded for both, and the message to count them
    expect($result)->toBe('2 publications '.$message)
        ->and(reviewStored('pub-ada')->get('verification_status'))->toBe($status)
        ->and(reviewStored('pub-both')->get('verified_by'))->toBe('vera');
})->with([
    'approve' => [ApprovePublications::class, 'approved', 'approved'],
    'reject' => [RejectPublications::class, 'rejected', 'rejected'],
]);

it('words the message for a single publication', function (): void {
    // Approve one publication as the verifier
    $this->actingAs($this->vera);

    // Expect the singular message
    expect((new ApprovePublications)->run(collect([reviewStored('pub-ada')]), []))->toBe('Publication approved');
});

it('turns a refusal into the message the listing shows, and records nothing', function (): void {
    // Run the action as a user who is not the verifier
    $this->actingAs($this->outsider);

    // Expect a runtime error naming the publication, and the publication untouched
    expect(fn () => (new RejectPublications)->run(collect([reviewStored('pub-ada')]), []))
        ->toThrow(RuntimeException::class, '"Ada paper"');
    expect(reviewStored('pub-ada')->get('verification_status'))->toBe('candidate');
});

it('refuses to run with nobody signed in', function (): void {
    // Run the action with no user
    expect(fn () => (new ApprovePublications)->run(collect([reviewStored('pub-ada')]), []))
        ->toThrow(RuntimeException::class, 'Sign in');
    expect(reviewStored('pub-ada')->get('verification_status'))->toBe('candidate');
});

it('describes the actions to the listing', function (): void {
    // Expect titles and a confirmation that warns a rejection is final
    expect(ApprovePublications::title())->toBe('Approve')
        ->and(RejectPublications::title())->toBe('Reject')
        ->and((new ApprovePublications)->buttonText())->toContain('Approve')
        ->and((new RejectPublications)->buttonText())->toContain('Reject')
        ->and((new ApprovePublications)->confirmationText())->toContain('Approve')
        ->and((new RejectPublications)->confirmationText())->toContain('stays rejected');
});

it("filters the listing to the signed-in verifier's candidates", function (): void {
    // Apply the filter as the verifier
    $this->actingAs($this->vera);
    $query = reviewQuery();
    (new AwaitingMyReview)->apply($query, ['awaiting' => true]);
    $ids = reviewResultIds($query);
    sort($ids);

    // Expect the verifier's candidates and nothing else
    expect($ids)->toBe(['pub-ada', 'pub-both']);
});

it('filters the listing to nothing with nobody signed in', function (): void {
    // Apply the filter with no user
    $query = reviewQuery();
    (new AwaitingMyReview)->apply($query, ['awaiting' => true]);

    // Expect no publication
    expect(reviewResultIds($query))->toBe([]);
});

it('offers the filter on the publications listing only', function (): void {
    // Build the filter for two listings
    $publications = new AwaitingMyReview;
    $publications->context(['collection' => 'publications']);

    $people = new AwaitingMyReview;
    $people->context(['collection' => 'people']);

    // Expect it on publications entries only, with a badge
    expect($publications->visibleTo('entries'))->toBeTrue()
        ->and($publications->visibleTo('terms'))->toBeFalse()
        ->and($people->visibleTo('entries'))->toBeFalse()
        ->and(AwaitingMyReview::title())->toBe('Awaiting my review')
        ->and($publications->badge(['awaiting' => true]))->toBe('Awaiting my review')
        ->and($publications->toArray()['fields'])->toBeArray();
});

it('registers the actions and the filter with Statamic', function (): void {
    // Read the provider's registrations
    $provider = new ReflectionClass(ServiceProvider::class);

    // Expect both actions and the filter
    expect($provider->getProperty('actions')->getDefaultValue())->toBe([ApprovePublications::class, RejectPublications::class])
        ->and($provider->getProperty('scopes')->getDefaultValue())->toBe([AwaitingMyReview::class]);
});
