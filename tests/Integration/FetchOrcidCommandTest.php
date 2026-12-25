<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\PendingCommand;
use Statamic\Entries\Collection as StoredCollection;
use Statamic\Entries\Entry as StoredEntry;
use Statamic\Facades\Entry;
use UAMSWeb\Aether\Scholarly\Tests\TestCase;

/**
 * `scholarly:fetch-orcid` stores ORCID works as candidate publications.
 *
 * @command  vendor/bin/pest tests/Integration/FetchOrcidCommandTest.php
 */

/**
 * Store a collection.
 *
 * @param  string  $handle  The collection handle.
 */
function fetchTestCollection(string $handle): void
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
function fetchTestEntry(string $collection, string $id, array $data): void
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
 * Start the fetch command with output that can be asserted.
 *
 * @param  TestCase  $test  The running test.
 * @return PendingCommand The command, not yet run.
 */
function fetchCommand(TestCase $test): PendingCommand
{
    // Fail the test with a clear message rather than a call on an exit status
    $command = $test->artisan('scholarly:fetch-orcid');

    return $command instanceof PendingCommand ? $command : throw new RuntimeException('The command ran before its output was asserted.');
}

/**
 * Read the stored publications.
 *
 * @return array<string, array<string, mixed>> The publications' data, keyed by the title.
 */
function storedPublications(): array
{
    // Key the fields the tests read by the publication's title
    $found = [];
    foreach (Entry::whereCollection('publications') as $publication) {
        if (! $publication instanceof StoredEntry) {
            continue;
        }

        $fields = [];
        foreach (['pmid', 'doi', 'journal', 'publication_date', 'source_apis', 'researchers', 'verification_status'] as $key) {
            $fields[$key] = $publication->get($key);
        }

        $title = $publication->get('title');
        if (is_string($title)) {
            $found[$title] = $fields;
        }
    }

    return $found;
}

/**
 * Read one field of a stored entry.
 *
 * @param  string  $id  The entry id.
 * @param  string  $key  The field handle.
 * @return mixed The stored value, or null when the entry or field is missing.
 */
function entryField(string $id, string $key): mixed
{
    // Read through the concrete entry class, which has the field getter
    $entry = Entry::find($id);

    return $entry instanceof StoredEntry ? $entry->get($key) : null;
}

beforeEach(function (): void {
    // Create the collections and one researcher with an ORCID iD, with the recorded response behind it
    fetchTestCollection('people');
    fetchTestCollection('publications');
    fetchTestEntry('people', 'ada', ['title' => 'Ada', 'orcid_id' => '0000-0002-1825-0097']);
    $this->works = (string) file_get_contents(__DIR__.'/../Fixtures/orcid/works.json');
});

it('creates one candidate per identifiable work, recording the source and the researcher', function (): void {
    // Serve the recorded response and run the command
    Http::fake(['pub.orcid.org/*' => Http::response($this->works)]);
    fetchCommand($this)->expectsOutputToContain('Created 2, updated 0, unchanged 0.')->assertSuccessful();

    // Expect the two identifiable works as candidates, each from ORCID and linked to the researcher
    $stored = storedPublications();
    expect($stored)->toHaveCount(2)
        ->and($stored['Obesity surgery outcomes at ten years'])->toMatchArray([
            'pmid' => '34000001',
            'doi' => '10.1000/abc.001',
            'journal' => 'Annals of Surgery',
            'publication_date' => '2021-06-15',
            'source_apis' => ['orcid'],
            'researchers' => ['ada'],
            'verification_status' => 'candidate',
        ])
        ->and($stored['A work known only by its DOI']['pmid'] ?? null)->toBeNull();
});

it('creates no duplicate on a second run', function (): void {
    // Run the command twice against the same response
    Http::fake(['pub.orcid.org/*' => Http::response($this->works)]);
    fetchCommand($this)->assertSuccessful();
    fetchCommand($this)->expectsOutputToContain('Created 0, updated 0, unchanged 2.')->assertSuccessful();

    // Expect the same two publications
    expect(storedPublications())->toHaveCount(2);
});

it('adds ORCID and the researcher to a work already stored under its PubMed id or DOI', function (): void {
    // Store a PubMed-sourced work matching by PubMed id, and a DOI-matching one with other casing
    fetchTestEntry('publications', 'p1', ['title' => 'Same work', 'pmid' => '34000001', 'source_apis' => ['pubmed'], 'researchers' => ['grace']]);
    fetchTestEntry('publications', 'p2', ['title' => 'Same DOI', 'doi' => '10.1000/only.doi', 'source_apis' => ['pubmed']]);
    Http::fake(['pub.orcid.org/*' => Http::response($this->works)]);

    // Run the command
    fetchCommand($this)->expectsOutputToContain('Created 0, updated 2, unchanged 0.')->assertSuccessful();

    // Expect each existing entry to gain ORCID and the researcher, and no second entry to appear
    $stored = storedPublications();
    expect($stored)->toHaveCount(2)
        ->and($stored['Same work']['source_apis'])->toBe(['pubmed', 'orcid'])
        ->and($stored['Same work']['researchers'])->toBe(['grace', 'ada'])
        ->and($stored['Same DOI']['source_apis'])->toBe(['pubmed', 'orcid']);
});

it('skips a researcher without an ORCID iD and says how many', function (): void {
    // Add two researchers without an iD, one with a blank value
    fetchTestEntry('people', 'bob', ['title' => 'Bob']);
    fetchTestEntry('people', 'cy', ['title' => 'Cy', 'orcid_id' => '  ']);
    Http::fake(['pub.orcid.org/*' => Http::response($this->works)]);

    // Run the command, and expect the count and a single request
    fetchCommand($this)->expectsOutputToContain('Skipped 2 without an ORCID iD')->assertSuccessful();
    Http::assertSentCount(1);
});

it('sets scholarly_last_fetched on a researcher it fetched', function (): void {
    // Serve the response and run the command
    Http::fake(['pub.orcid.org/*' => Http::response($this->works)]);
    fetchCommand($this)->assertSuccessful();

    // Expect a timestamp on the researcher
    expect(entryField('ada', 'scholarly_last_fetched'))->toMatch('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}$/');
});

it('names the researcher and iD of a failure, keeps its timestamp and still fetches the others', function (): void {
    // Add a second researcher whose ORCID request fails, with a timestamp from an earlier run
    fetchTestEntry('people', 'bad', ['title' => 'Bad Case', 'orcid_id' => '0000-0001-0000-0002', 'scholarly_last_fetched' => '2026-01-01 00:00']);
    Http::fake([
        'pub.orcid.org/v3.0/0000-0001-0000-0002/works' => Http::response('{}', 429),
        'pub.orcid.org/*' => Http::response($this->works),
    ]);

    // Run the command, expecting a failure that names the researcher and the iD
    fetchCommand($this)
        ->expectsOutputToContain('Bad Case (0000-0001-0000-0002): ORCID answered HTTP 429.')
        ->expectsOutputToContain('1 failed')
        ->assertFailed();

    // Expect the failed researcher's timestamp unchanged, and the other researcher's works stored
    expect(entryField('bad', 'scholarly_last_fetched'))->toBe('2026-01-01 00:00')
        ->and(storedPublications())->toHaveCount(2);
});

it('reads researchers from the configured collections only', function (): void {
    // Configure the researchers collection, leaving the people collection's iD unread
    config(['aether-scholarly.researcher_collections' => ['researchers']]);
    fetchTestCollection('researchers');
    fetchTestEntry('researchers', 'rae', ['title' => 'Rae', 'orcid_id' => '0000-0003-0000-0001']);
    Http::fake(['pub.orcid.org/*' => Http::response($this->works)]);

    // Run the command
    fetchCommand($this)->assertSuccessful();

    // Expect a single request, for the configured collection's researcher only
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), '0000-0003-0000-0001'));
});
