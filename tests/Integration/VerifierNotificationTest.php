<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Statamic\Auth\File\User as FileUser;
use Statamic\Entries\Collection as StoredCollection;
use Statamic\Entries\Entry as StoredEntry;
use Statamic\Facades\Entry;
use UAMSWeb\Aether\Scholarly\Notifications\CandidateNotice;
use UAMSWeb\Aether\Scholarly\Widgets\PendingReviews;

/**
 * Verifiers are told about new candidates by email and webhook, one by one or in a digest, and the widget lists them.
 *
 * @command  vendor/bin/pest tests/Integration/VerifierNotificationTest.php
 */

/**
 * Store an entry.
 *
 * @param  string  $collection  The collection handle.
 * @param  string  $id  The entry id, also its slug.
 * @param  array<string, mixed>  $data  The entry data.
 */
function noticeEntry(string $collection, string $id, array $data): void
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
 * Store a user.
 *
 * @param  string  $id  The user id.
 * @return FileUser The saved user.
 */
function noticeUser(string $id): FileUser
{
    // Build and save one step at a time, as the setters return untyped values
    $user = new FileUser;
    $user->id($id);
    $user->email($id.'@example.test');
    $user->save();

    return $user;
}

/**
 * Store a candidate publication for the researcher.
 *
 * @param  string  $id  The publication id.
 * @param  string  $title  The title.
 * @param  array<string, mixed>  $more  Further data.
 */
function noticeCandidate(string $id, string $title, array $more = []): void
{
    noticeEntry('publications', $id, $more + [
        'title' => $title,
        'journal' => 'Journal of Metabolic Surgery',
        'publication_date' => '2020-05-01',
        'authors' => [['name' => 'Leonard McCoy', 'affiliation' => null]],
        'confidence_score' => 0.62,
        'researchers' => ['leonard'],
        'verification_status' => 'candidate',
    ]);
}

/**
 * A stored publication by id.
 *
 * @param  string  $id  The id.
 * @return StoredEntry The publication.
 */
function noticeStored(string $id): StoredEntry
{
    $entry = Entry::find($id);
    expect($entry)->toBeInstanceOf(StoredEntry::class);

    return $entry instanceof StoredEntry ? $entry : throw new RuntimeException("No entry {$id}.");
}

beforeEach(function (): void {
    // Create the collections, a verifier and a researcher the verifier looks after
    foreach (['people', 'publications'] as $handle) {
        $collection = new StoredCollection;
        $collection->handle($handle);
        $collection->title(ucfirst($handle));
        $collection->save();
    }

    noticeUser('chapel');
    noticeEntry('people', 'leonard', ['title' => 'Leonard McCoy', 'scholarly_verifier' => ['chapel']]);
    config(['aether-scholarly.notifications.webhook_url' => 'https://hooks.example.test/scholarly']);
    Mail::fake();
    Http::fake(['hooks.example.test/*' => Http::response('ok')]);
});

it('emails and posts one notice per new candidate, naming the researcher, count, details and review link', function (): void {
    // Store two new candidates and turn on the webhook
    config(['aether-scholarly.notifications.channels' => ['mail' => true, 'webhook' => true, 'cp' => true]]);
    noticeCandidate('p1', 'Gastric bypass and weight loss');
    noticeCandidate('p2', 'A second paper');

    // Run the sweep
    $exit = Artisan::call('scholarly:notify');

    // Expect two emails to the verifier with the content, and two webhook calls
    expect($exit)->toBe(0);
    Mail::assertSent(CandidateNotice::class, 2);
    Mail::assertSent(CandidateNotice::class, fn (CandidateNotice $mail): bool => $mail->hasTo('chapel@example.test')
        && str_contains($mail->text, 'Leonard McCoy')
        && str_contains($mail->text, 'Pending for you in all: 2')
        && str_contains($mail->text, 'Gastric bypass and weight loss (Journal of Metabolic Surgery, 2020) by Leonard McCoy, score 0.62')
        && str_contains($mail->text, 'collections/publications'));
    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://hooks.example.test/scholarly'
        && str_contains($request->body(), '"pending":2')
        && str_contains($request->body(), '"researchers":["Leonard McCoy"]'));
});

it('sends nothing on a disabled channel and does not repeat a candidate already notified', function (): void {
    // Email only, and one candidate already notified
    config(['aether-scholarly.notifications.channels' => ['mail' => true, 'webhook' => false, 'cp' => false]]);
    noticeCandidate('p1', 'Already told', ['notified_at' => '2026-12-24 08:00']);
    noticeCandidate('p2', 'New one');

    // Sweep twice
    Artisan::call('scholarly:notify');
    Artisan::call('scholarly:notify');

    // Expect one email for the new one only, no webhook call, and the new one now marked
    Mail::assertSent(CandidateNotice::class, 1);
    Http::assertNothingSent();
    expect(noticeStored('p2')->get('notified_at'))->toBeString()
        ->and(noticeStored('p1')->get('notified_at'))->toBe('2026-12-24 08:00');
});

it('sends one email and one webhook call per verifier in digest mode, covering every pending candidate', function (): void {
    // Digest mode with three new candidates
    config(['aether-scholarly.notifications.channels' => ['mail' => true, 'webhook' => true, 'cp' => true], 'aether-scholarly.notifications.digest' => true]);
    noticeCandidate('p1', 'First');
    noticeCandidate('p2', 'Second');
    noticeCandidate('p3', 'Third');

    // Sweep, then sweep again the next day
    Artisan::call('scholarly:notify');
    $output = Artisan::output();
    Artisan::call('scholarly:notify');

    // Expect one digest listing all three, and nothing the second time
    expect($output)->toContain('Covered 3 candidates for 1 verifiers. 0 sends failed.');
    Mail::assertSent(CandidateNotice::class, 1);
    Mail::assertSent(CandidateNotice::class, fn (CandidateNotice $mail): bool => str_contains($mail->text, '3 new publications') && str_contains($mail->text, 'Third'));
    Http::assertSentCount(1);
});

it('logs a failing webhook, still emails, and reports the failure', function (): void {
    // A webhook that answers 500
    config(['aether-scholarly.notifications.webhook_url' => 'https://failing.example.test/scholarly']);
    Http::fake(['failing.example.test/*' => Http::response('no', 500)]);
    config(['aether-scholarly.notifications.channels' => ['mail' => true, 'webhook' => true, 'cp' => true]]);
    noticeCandidate('p1', 'Only one');
    Log::shouldReceive('warning')->once()->with('Scholarly notifications: the webhook answered 500.');

    // Run the sweep
    $exit = Artisan::call('scholarly:notify');

    // Expect the email sent anyway, a failing exit, and the candidate marked so it is not repeated
    expect($exit)->toBe(1);
    Mail::assertSent(CandidateNotice::class, 1);
    expect(noticeStored('p1')->get('notified_at'))->toBeString();
});

it('notifies as part of an import unless digest mode is on', function (): void {
    // Import a file for the researcher with the default channels
    $file = __DIR__.'/../Fixtures/import/export.csv';
    Artisan::call('scholarly:import', ['file' => $file, '--researcher' => 'leonard']);

    // Expect one email per created candidate
    Mail::assertSent(CandidateNotice::class, 2);
});

it('leaves candidates of a researcher with no verifier alone, and warns about a verifier who is not a user', function (): void {
    // One researcher with no verifier, one whose verifier does not exist
    config(['aether-scholarly.notifications.channels' => ['mail' => true, 'webhook' => false, 'cp' => true]]);
    noticeEntry('people', 'nobody', ['title' => 'No Verifier']);
    noticeEntry('people', 'ghost', ['title' => 'Ghost', 'scholarly_verifier' => ['missing']]);
    noticeCandidate('p1', 'Orphan', ['researchers' => ['nobody']]);
    noticeCandidate('p2', 'Ghost paper', ['researchers' => ['ghost']]);
    Log::shouldReceive('warning')->once()->with('Scholarly notifications: the verifier missing is not a user, so their candidates were not announced.');

    // Run the sweep
    Artisan::call('scholarly:notify');

    // Expect nothing sent, the orphan left unmarked, and the ghost paper marked
    Mail::assertNothingSent();
    expect(noticeStored('p1')->get('notified_at'))->toBeNull()
        ->and(noticeStored('p2')->get('notified_at'))->toBeString();
});

it("lists the signed-in verifier's pending candidates in the dashboard widget, and nothing when the channel is off", function (): void {
    // Sign in the verifier, with one pending candidate of theirs and one of someone else's
    config(['aether-scholarly.notifications.channels' => ['mail' => false, 'webhook' => false, 'cp' => true]]);
    noticeEntry('people', 'other', ['title' => 'Other']);
    noticeCandidate('p1', 'Mine <b>bold</b>');
    noticeCandidate('p2', 'Not mine', ['researchers' => ['other']]);
    $this->actingAs(noticeUser('chapel'));

    // Render the widget
    $html = (string) (new PendingReviews)->html();

    // Expect the one candidate, escaped, with the count and link, then nothing with the channel off
    expect($html)->toContain('1 awaiting your review.')
        ->and($html)->toContain('<h2')
        ->and($html)->toContain('Publications awaiting review')
        ->and($html)->toContain('<li>Mine &lt;b&gt;bold&lt;/b&gt;</li>')
        ->and($html)->toContain('list-style:disc')
        ->and($html)->toMatch('/<a href="[^"]*collections\/publications" style="[^"]*text-decoration:underline/')
        ->and($html)->not->toContain('Not mine')
        ->and($html)->toContain('collections/publications');
    config(['aether-scholarly.notifications.channels' => ['mail' => false, 'webhook' => false, 'cp' => false]]);
    expect((string) (new PendingReviews)->html())->toBe('');
});

it('shows no empty list in the dashboard widget when nothing is pending', function (): void {
    // Sign in a verifier with no pending candidates
    config(['aether-scholarly.notifications.channels' => ['mail' => false, 'webhook' => false, 'cp' => true]]);
    $this->actingAs(noticeUser('chapel'));
    $html = (string) (new PendingReviews)->html();

    // Expect the count and the link, and no list element
    expect($html)->toContain('0 awaiting your review.')
        ->and($html)->toContain('Review publications')
        ->and($html)->not->toContain('<ul');
});
