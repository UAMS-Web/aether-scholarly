<?php

declare(strict_types=1);

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Statamic\Entries\Collection as StoredCollection;
use Statamic\Entries\Entry as StoredEntry;
use Statamic\Facades\Entry;
use UAMSWeb\Aether\Scholarly\Publications\WorkRecord;
use UAMSWeb\Aether\Scholarly\Sources\ScopusClient;
use UAMSWeb\Aether\Scholarly\Sources\SourceException;

/**
 * The Scopus client and `scholarly:fetch-scopus` turn a recorded response into hard-identifier candidates.
 *
 * The fixtures under `tests/Fixtures/scopus` follow the vendor's documented response shape; they are not captured from a live account, which needs an institutional subscription.
 *
 * @command  vendor/bin/pest tests/Integration/ScopusSourceTest.php
 */

/**
 * Read a fixture.
 *
 * @param  string  $name  The file name under `tests/Fixtures/scopus`.
 * @return string The file's contents.
 */
function scopusFixture(string $name): string
{
    return file_get_contents(__DIR__.'/../Fixtures/scopus/'.$name) ?: throw new RuntimeException("Missing fixture {$name}.");
}

/**
 * Store an entry.
 *
 * @param  string  $collection  The collection handle.
 * @param  string  $id  The entry id, also its slug.
 * @param  array<string, mixed>  $data  The entry data.
 */
function scopusEntry(string $collection, string $id, array $data): void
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
 * Read a field of the stored publication with a title.
 *
 * @param  string  $title  The title.
 * @param  string  $field  The field handle.
 * @return mixed The value, or null when no publication has the title.
 */
function scopusStored(string $title, string $field): mixed
{
    foreach (Entry::whereCollection('publications') as $publication) {
        if ($publication instanceof StoredEntry && $publication->get('title') === $title) {
            return $publication->get($field);
        }
    }

    return null;
}

beforeEach(function (): void {
    // Create the collections and a researcher with the identifier
    foreach (['people', 'publications'] as $handle) {
        $collection = new StoredCollection;
        $collection->handle($handle);
        $collection->title(ucfirst($handle));
        $collection->save();
    }

    scopusEntry('people', 'leonard', ['title' => 'Leonard McCoy', 'scopus_author_id' => '57190000001']);
});

it('reports itself unconfigured while the key is empty', function (): void {
    // Expect the source to be off with no key and on with one
    config(['aether-scholarly.scopus_api_key' => null]);
    expect((new ScopusClient)->configured())->toBeFalse();

    config(['aether-scholarly.scopus_api_key' => 'key']);
    expect((new ScopusClient)->configured())->toBeTrue();
});

it('reads the title, identifiers, journal, date, authors and the ORCID cross-reference of each entry', function (): void {
    // Serve the recorded search with a key configured
    config(['aether-scholarly.scopus_api_key' => 'key']);
    Http::fake(['*api.elsevier.com*' => Http::response(scopusFixture('search.json'))]);
    $result = (new ScopusClient)->works('57190000001');

    // Expect the first entry in full, with the DOI lower-cased and the Scopus and ORCID identifiers, and the untitled entry described
    expect($result['works'][0])->toEqual(new WorkRecord(
        'Gastric bypass and weight loss',
        '31000001',
        '10.1000/jms.2020.201',
        'Journal of Metabolic Surgery',
        '2020-06-15',
        '12',
        '3',
        '201-209',
        [['name' => 'McCoy L.M.', 'affiliation' => '60000001'], ['name' => 'Chapel C.', 'affiliation' => null]],
        authorIdentifiers: ['scopus:57190000001', 'orcid:0000-0002-1825-0097'],
    ))
        ->and($result['works'][1]->pmid)->toBeNull()
        ->and($result['works'][1]->authorIdentifiers)->toBe(['scopus:57190000001'])
        ->and($result['works'])->toHaveCount(2)
        ->and($result['problems'])->toBe(['a Scopus entry has no title']);
});

it('sends the key, the author id query and the page size', function (): void {
    // Serve an empty result and capture the request
    config(['aether-scholarly.scopus_api_key' => 'secret-key']);
    Http::fake(['*api.elsevier.com*' => Http::response(scopusFixture('empty.json'))]);
    $result = (new ScopusClient)->works('57190000001');

    // Expect no works from an empty result set, and the request to carry the key and the query
    expect($result)->toBe(['works' => [], 'problems' => []]);
    Http::assertSent(fn (Request $request): bool => $request->hasHeader('X-ELS-APIKey', 'secret-key')
        && str_contains(urldecode($request->url()), 'query=AU-ID(57190000001)')
        && str_contains($request->url(), 'count=200'));
});

it('refuses to fetch without a key', function (): void {
    // Expect the failure to name the missing key
    config(['aether-scholarly.scopus_api_key' => null]);
    expect(fn (): array => (new ScopusClient)->works('57190000001'))->toThrow(SourceException::class, 'No Scopus API key is configured.');
});

it('refuses an error response, naming its status', function (int $status): void {
    // Serve an error
    config(['aether-scholarly.scopus_api_key' => 'key']);
    Http::fake(['*api.elsevier.com*' => Http::response('{}', $status)]);

    // Expect the failure to name the status
    expect(fn (): array => (new ScopusClient)->works('57190000001'))->toThrow(SourceException::class, "Scopus answered HTTP {$status}.");
})->with(['unauthorized' => 401, 'rate limited' => 429, 'server error' => 500]);

it('refuses a payload without a result list', function (string $body): void {
    // Serve the payload
    config(['aether-scholarly.scopus_api_key' => 'key']);
    Http::fake(['*api.elsevier.com*' => Http::response($body)]);

    // Expect the failure to say the payload was unusable
    expect(fn (): array => (new ScopusClient)->works('57190000001'))->toThrow(SourceException::class, 'Scopus returned a payload without a result list.');
})->with([
    'service error' => fn (): string => scopusFixture('malformed.json'),
    'not JSON' => 'this is not json',
]);

it('turns a connection failure into a source failure', function (): void {
    // Make the request fail to connect
    config(['aether-scholarly.scopus_api_key' => 'key']);
    Http::fake(['*api.elsevier.com*' => fn (): never => throw new ConnectionException('Connection refused')]);

    // Expect the failure to carry the reason
    expect(fn (): array => (new ScopusClient)->works('57190000001'))->toThrow(SourceException::class, 'Scopus could not be reached: Connection refused');
});

it('stores each entry as a hard-identifier candidate with its author identifiers', function (): void {
    // Run the command with a key against the recorded search
    config(['aether-scholarly.scopus_api_key' => 'key']);
    Http::fake(['*api.elsevier.com*' => Http::response(scopusFixture('search.json'))]);
    $exit = Artisan::call('scholarly:fetch-scopus');

    // Expect the identifiable entry stored with the source, a certain score and the identifiers, and the one without an identifier left out
    expect($exit)->toBe(0)
        ->and(Artisan::output())->toContain('Created 1,')
        ->and(scopusStored('Gastric bypass and weight loss', 'source_apis'))->toBe(['scopus'])
        ->and(scopusStored('Gastric bypass and weight loss', 'confidence_score'))->toBe(1.0)
        ->and(scopusStored('Gastric bypass and weight loss', 'author_identifiers'))->toBe(['scopus:57190000001', 'orcid:0000-0002-1825-0097'])
        ->and(scopusStored('A record with no identifiers', 'title'))->toBeNull();
});

it('is skipped with one log line while the key is empty, and fetches nothing', function (): void {
    // Run the command with no key, watching the log and the network
    config(['aether-scholarly.scopus_api_key' => null]);
    Log::shouldReceive('info')->once();
    Http::fake();
    $exit = Artisan::call('scholarly:fetch-scopus');

    // Expect success, one log line naming the key, a message, and no request
    expect($exit)->toBe(0)
        ->and(Artisan::output())->toContain('Scopus is not configured (SCOPUS_API_KEY is empty), so it was skipped.');
    Http::assertNothingSent();
});

it('names the researcher and identifier of a failure and exits with failure', function (): void {
    // Serve a refusal
    config(['aether-scholarly.scopus_api_key' => 'key']);
    Http::fake(['*api.elsevier.com*' => Http::response('{}', 429)]);
    $exit = Artisan::call('scholarly:fetch-scopus');

    // Expect the failure reported by researcher and identifier
    expect($exit)->toBe(1)
        ->and(Artisan::output())->toContain('Leonard McCoy (57190000001): Scopus answered HTTP 429.');
});
