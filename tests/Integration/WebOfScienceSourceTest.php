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
use UAMSWeb\Aether\Scholarly\Sources\SourceException;
use UAMSWeb\Aether\Scholarly\Sources\WebOfScienceClient;

/**
 * The Web of Science client and `scholarly:fetch-wos` turn a recorded response into hard-identifier candidates.
 *
 * The fixtures under `tests/Fixtures/wos` follow the vendor's documented response shape; they are not captured from a live account, which needs an institutional subscription.
 *
 * @command  vendor/bin/pest tests/Integration/WebOfScienceSourceTest.php
 */

/**
 * Read a fixture.
 *
 * @param  string  $name  The file name under `tests/Fixtures/wos`.
 * @return string The file's contents.
 */
function wosFixture(string $name): string
{
    return file_get_contents(__DIR__.'/../Fixtures/wos/'.$name) ?: throw new RuntimeException("Missing fixture {$name}.");
}

/**
 * Store an entry.
 *
 * @param  string  $collection  The collection handle.
 * @param  string  $id  The entry id, also its slug.
 * @param  array<string, mixed>  $data  The entry data.
 */
function wosEntry(string $collection, string $id, array $data): void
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
function wosStored(string $title, string $field): mixed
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

    wosEntry('people', 'leonard', ['title' => 'Leonard McCoy', 'wos_researcher_id' => 'A-1234-2008']);
});

/**
 * Serve the two recorded pages, whichever page the request asks for.
 */
function wosFakePages(): void
{
    Http::fake(fn (Request $request) => str_contains($request->url(), 'page=2')
        ? Http::response(wosFixture('documents-page2.json'))
        : Http::response(wosFixture('documents-page1.json')));
}

it('reports itself unconfigured while the key is empty', function (): void {
    // Expect the source to be off with no key and on with one
    config(['aether-scholarly.wos_api_key' => null]);
    expect((new WebOfScienceClient)->configured())->toBeFalse();

    config(['aether-scholarly.wos_api_key' => 'key']);
    expect((new WebOfScienceClient)->configured())->toBeTrue();
});

it('reads every page, with each hit in full and the ORCID cross-reference', function (): void {
    // Serve both recorded pages with a key configured
    config(['aether-scholarly.wos_api_key' => 'key']);
    wosFakePages();
    $result = (new WebOfScienceClient)->works('A-1234-2008');

    // Expect the first hit in full, the page-two hit, and the title-less hit described
    expect($result['works'])->toHaveCount(2)
        ->and($result['works'][0])->toEqual(new WorkRecord(
            'Gastric bypass and weight loss',
            '31000001',
            '10.1000/jms.2020.201',
            'Journal of Metabolic Surgery',
            '2020-01-01',
            '12',
            '3',
            '201-209',
            [['name' => 'McCoy, Leonard M', 'affiliation' => null], ['name' => 'Chapel, Christine', 'affiliation' => null]],
            authorIdentifiers: ['wos:A-1234-2008', 'orcid:0000-0002-1825-0097'],
        ))
        ->and($result['works'][1]->title)->toBe('A record on page two')
        ->and($result['works'][1]->doi)->toBeNull()
        ->and($result['problems'])->toBe(['a Web of Science hit has no title']);
    Http::assertSentCount(2);
});

it('sends the key, the researcher id query and the page size', function (): void {
    // Serve the pages and capture the requests
    config(['aether-scholarly.wos_api_key' => 'secret-key']);
    wosFakePages();
    (new WebOfScienceClient)->works('A-1234-2008');

    // Expect the key header and the query on the first request
    Http::assertSent(fn (Request $request): bool => $request->hasHeader('X-ApiKey', 'secret-key')
        && str_contains(urldecode($request->url()), 'q=AI=(A-1234-2008)')
        && str_contains($request->url(), 'limit=50')
        && str_contains($request->url(), 'page=1'));
});

it('refuses to fetch without a key', function (): void {
    // Expect the failure to name the missing key
    config(['aether-scholarly.wos_api_key' => null]);
    expect(fn (): array => (new WebOfScienceClient)->works('A-1234-2008'))->toThrow(SourceException::class, 'No Web of Science API key is configured.');
});

it('refuses an error response, naming its status', function (int $status): void {
    // Serve an error
    config(['aether-scholarly.wos_api_key' => 'key']);
    Http::fake(['*api.clarivate.com*' => Http::response('{}', $status)]);

    // Expect the failure to name the status
    expect(fn (): array => (new WebOfScienceClient)->works('A-1234-2008'))->toThrow(SourceException::class, "Web of Science answered HTTP {$status}.");
})->with(['unauthorized' => 401, 'rate limited' => 429, 'server error' => 500]);

it('refuses a payload without a hit list', function (string $body): void {
    // Serve the payload
    config(['aether-scholarly.wos_api_key' => 'key']);
    Http::fake(['*api.clarivate.com*' => Http::response($body)]);

    // Expect the failure to say the payload was unusable
    expect(fn (): array => (new WebOfScienceClient)->works('A-1234-2008'))->toThrow(SourceException::class, 'Web of Science returned a payload without a hit list.');
})->with([
    'message only' => fn (): string => wosFixture('malformed.json'),
    'not JSON' => 'this is not json',
]);

it('turns a connection failure into a source failure', function (): void {
    // Make the request fail to connect
    config(['aether-scholarly.wos_api_key' => 'key']);
    Http::fake(['*api.clarivate.com*' => fn (): never => throw new ConnectionException('Connection refused')]);

    // Expect the failure to carry the reason
    expect(fn (): array => (new WebOfScienceClient)->works('A-1234-2008'))->toThrow(SourceException::class, 'Web of Science could not be reached: Connection refused');
});

it('stores each hit with an identifier as a hard-identifier candidate with its author identifiers', function (): void {
    // Run the command with a key against the recorded pages
    config(['aether-scholarly.wos_api_key' => 'key']);
    wosFakePages();
    $exit = Artisan::call('scholarly:fetch-wos');
    $output = Artisan::output();

    // Expect the hit with identifiers stored with the source, a certain score and the identifiers, and the one with none counted as unidentified
    expect($exit)->toBe(0)
        ->and($output)->toContain('Created 1,')
        ->and($output)->toContain('1 works without a PubMed id or DOI')
        ->and(wosStored('Gastric bypass and weight loss', 'source_apis'))->toBe(['wos'])
        ->and(wosStored('Gastric bypass and weight loss', 'confidence_score'))->toBe(1.0)
        ->and(wosStored('Gastric bypass and weight loss', 'author_identifiers'))->toBe(['wos:A-1234-2008', 'orcid:0000-0002-1825-0097']);
});

it('is skipped with one log line while the key is empty, and fetches nothing', function (): void {
    // Run the command with no key, watching the log and the network
    config(['aether-scholarly.wos_api_key' => null]);
    Log::shouldReceive('info')->once();
    Http::fake();
    $exit = Artisan::call('scholarly:fetch-wos');

    // Expect success, one log line naming the key, a message, and no request
    expect($exit)->toBe(0)
        ->and(Artisan::output())->toContain('Web of Science is not configured (WOS_API_KEY is empty), so it was skipped.');
    Http::assertNothingSent();
});

it('names the researcher and identifier of a failure and exits with failure', function (): void {
    // Serve a refusal
    config(['aether-scholarly.wos_api_key' => 'key']);
    Http::fake(['*api.clarivate.com*' => Http::response('{}', 429)]);
    $exit = Artisan::call('scholarly:fetch-wos');

    // Expect the failure reported by researcher and identifier
    expect($exit)->toBe(1)
        ->and(Artisan::output())->toContain('Leonard McCoy (A-1234-2008): Web of Science answered HTTP 429.');
});
