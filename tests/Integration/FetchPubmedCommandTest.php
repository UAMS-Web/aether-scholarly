<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Illuminate\Testing\PendingCommand;
use Statamic\Entries\Collection as StoredCollection;
use Statamic\Entries\Entry as StoredEntry;
use Statamic\Facades\Entry;
use UAMSWeb\Aether\Scholarly\Sources\PubmedClient;
use UAMSWeb\Aether\Scholarly\Tests\TestCase;

/**
 * `scholarly:fetch-pubmed` stores PubMed results as candidate publications.
 *
 * @command  vendor/bin/pest tests/Integration/FetchPubmedCommandTest.php
 */

/**
 * The search term the faked PubMed refuses, or an empty string for none.
 */
final class PubmedRefusal
{
    public static string $term = '';
}

/**
 * Store a collection.
 *
 * @param  string  $handle  The collection handle.
 */
function pubmedCommandCollection(string $handle): void
{
    // Build and save one step at a time, as the setters return untyped values
    $collection = new StoredCollection;
    $collection->handle($handle);
    $collection->title(ucfirst($handle));
    $collection->save();
}

/**
 * Store an entry.
 *
 * @param  string  $collection  The collection handle.
 * @param  string  $id  The entry id, also its slug.
 * @param  array<string, mixed>  $data  The entry data.
 */
function pubmedCommandEntry(string $collection, string $id, array $data): void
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
 * Start the command with output that can be asserted.
 *
 * @param  TestCase  $test  The running test.
 * @return PendingCommand The command, not yet run.
 */
function pubmedCommand(TestCase $test): PendingCommand
{
    // Fail the test with a clear message rather than a call on an exit status
    $command = $test->artisan('scholarly:fetch-pubmed');

    return $command instanceof PendingCommand ? $command : throw new RuntimeException('The command ran before its output was asserted.');
}

/**
 * Read one field of the stored publication with a PubMed id.
 *
 * @param  string  $pmid  The PubMed id.
 * @param  string  $field  The field handle.
 * @return mixed The field's value, or null when no publication has the id.
 */
function pubmedStoredField(string $pmid, string $field): mixed
{
    // Find the publication by its PubMed id
    foreach (Entry::whereCollection('publications') as $publication) {
        if ($publication instanceof StoredEntry && $publication->get('pmid') === $pmid) {
            return $publication->get($field);
        }
    }

    return null;
}

/**
 * Read the PubMed ids of the stored publications.
 *
 * @return list<string> The ids, in storage order.
 */
function pubmedStoredIds(): array
{
    // Collect the id of each publication that has one
    $ids = [];
    foreach (Entry::whereCollection('publications') as $publication) {
        if ($publication instanceof StoredEntry && is_string($publication->get('pmid'))) {
            $ids[] = $publication->get('pmid');
        }
    }

    return $ids;
}

beforeEach(function (): void {
    // Create the collections and one researcher with an author string, and serve the recorded responses
    Sleep::fake();
    pubmedCommandCollection('people');
    pubmedCommandCollection('publications');
    pubmedCommandEntry('people', 'leonard', ['title' => 'Leonard', 'pubmed_author_string' => 'mccoy lm']);
    // A search for the refused term is answered the way PubMed answers a client over its rate limit
    PubmedRefusal::$term = '';
    Http::fake(fn (Request $request) => match (true) {
        PubmedRefusal::$term !== '' && str_contains(urldecode($request->url()), 'term='.PubmedRefusal::$term) => Http::response('{}', 429),
        str_contains($request->url(), 'esearch.fcgi') => Http::response((string) file_get_contents(__DIR__.'/../Fixtures/pubmed/esearch.json')),
        default => Http::response((string) file_get_contents(__DIR__.'/../Fixtures/pubmed/efetch.xml')),
    });
});

it('creates one candidate per readable result, recording pubmed as the source', function (): void {
    // Run the command
    pubmedCommand($this)->expectsOutputToContain('Created 3, updated 0, unchanged 0.')->assertSuccessful();

    // Expect the three readable results as candidates from PubMed, linked to the researcher, with the journal details
    expect(pubmedStoredIds())->toHaveCount(3);
    foreach (['31000001', '31000002', '31000003'] as $pmid) {
        expect(pubmedStoredField($pmid, 'verification_status'))->toBe('candidate')
            ->and(pubmedStoredField($pmid, 'source_apis'))->toBe(['pubmed'])
            ->and(pubmedStoredField($pmid, 'researchers'))->toBe(['leonard']);
    }

    expect(pubmedStoredField('31000001', 'volume'))->toBe('12')
        ->and(pubmedStoredField('31000001', 'authors'))->toHaveCount(2);
});

it('says the unauthenticated rate limit applies when no key is configured', function (): void {
    // Run the command with no key
    pubmedCommand($this)->expectsOutputToContain('No PubMed API key is configured')->assertSuccessful();
});

it('stays quiet about the key when one is configured', function (): void {
    // Configure a key
    config(['aether-scholarly.pubmed_api_key' => 'secret-key']);

    // Run the command and expect the key to be sent
    pubmedCommand($this)->doesntExpectOutputToContain('No PubMed API key')->assertSuccessful();
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'api_key=secret-key'));
});

it('adds pubmed to a work already stored from ORCID, without a second entry', function (): void {
    // Store the first work as an ORCID result, under its DOI in another case
    pubmedCommandEntry('publications', 'from-orcid', ['title' => 'Gastric bypass', 'doi' => '10.1000/jms.2020.201', 'source_apis' => ['orcid'], 'researchers' => ['leonard']]);

    // Run the command
    pubmedCommand($this)->expectsOutputToContain('Created 2, updated 1, unchanged 0.')->assertSuccessful();

    // Expect the existing entry to gain pubmed and no entry to be added for it
    expect(Entry::find('from-orcid') instanceof StoredEntry ? Entry::find('from-orcid')->get('source_apis') : null)->toBe(['orcid', 'pubmed'])
        ->and(Entry::whereCollection('publications'))->toHaveCount(3);
});

it('creates no duplicate on a second run', function (): void {
    // Run the command twice
    pubmedCommand($this)->assertSuccessful();
    pubmedCommand($this)->expectsOutputToContain('Created 0, updated 0, unchanged 3.')->assertSuccessful();

    // Expect the same three publications
    expect(Entry::whereCollection('publications'))->toHaveCount(3);
});

it('skips a researcher without an author string and counts it', function (): void {
    // Add researchers without a string, one blank
    pubmedCommandEntry('people', 'plain', ['title' => 'Plain']);
    pubmedCommandEntry('people', 'blank', ['title' => 'Blank', 'pubmed_author_string' => ' ']);

    // Run the command, and expect the count and a single search
    pubmedCommand($this)->expectsOutputToContain('Skipped 2 without a PubMed author string')->assertSuccessful();
    Http::assertSentCount(2);
});

it('names the researcher and query of an unreadable article and carries on', function (): void {
    // Run the command
    pubmedCommand($this)
        ->expectsOutputToContain('Leonard (mccoy lm): an article has no PubMed id')
        ->expectsOutputToContain('Leonard (mccoy lm): PMID 31000004 has no title')
        ->expectsOutputToContain('2 malformed records')
        ->assertSuccessful();

    // Expect the readable articles to be stored and the fetch recorded
    expect(pubmedStoredIds())->toHaveCount(3);
});

it('names the researcher and query of a failure, keeps its timestamp and still fetches the others', function (): void {
    // Add a researcher whose search is refused, with a timestamp from an earlier run
    pubmedCommandEntry('people', 'limited', ['title' => 'Limited', 'pubmed_author_string' => 'bad xx', 'scholarly_last_fetched' => '2026-01-01 00:00']);
    PubmedRefusal::$term = 'bad xx';

    // Run the command, expecting a failure that names the researcher and the query
    pubmedCommand($this)
        ->expectsOutputToContain('Limited (bad xx): PubMed answered HTTP 429.')
        ->assertFailed();

    // Expect the failed researcher's timestamp unchanged, and the other researcher's results stored
    $limited = Entry::find('limited');
    expect($limited instanceof StoredEntry ? $limited->get('scholarly_last_fetched') : null)->toBe('2026-01-01 00:00')
        ->and(pubmedStoredIds())->toHaveCount(3);
});

it('searches for every researcher with one shared client, so the request spacing holds across the run', function (): void {
    // Add a second researcher, so the run sends four requests
    pubmedCommandEntry('people', 'second', ['title' => 'Second', 'pubmed_author_string' => 'chapel c']);

    // Run the command
    pubmedCommand($this)->assertSuccessful();

    // Expect every request sent and the client to be one instance, since its spacing state lives on it
    Http::assertSentCount(4);
    expect(app(PubmedClient::class))->toBe(app(PubmedClient::class));
});
