<?php

declare(strict_types=1);

use Carbon\CarbonInterval;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use UAMSWeb\Aether\Scholarly\Publications\WorkRecord;
use UAMSWeb\Aether\Scholarly\Sources\PubmedClient;
use UAMSWeb\Aether\Scholarly\Sources\SourceException;

/**
 * The PubMed client searches by author string and reads the records.
 *
 * @command  vendor/bin/pest tests/Integration/PubmedClientTest.php
 */

/**
 * Read a recorded response.
 *
 * @param  string  $name  The file name under `tests/Fixtures/pubmed`.
 * @return string The file's contents.
 */
function pubmedFixture(string $name): string
{
    // Fail loudly when a fixture is missing
    return file_get_contents(__DIR__.'/../Fixtures/pubmed/'.$name) ?: throw new RuntimeException("Missing fixture {$name}.");
}

/**
 * Serve the recorded search and fetch responses.
 *
 * @param  string  $search  The search fixture.
 * @param  string  $fetch  The fetch fixture.
 */
function fakePubmed(string $search = 'esearch.json', string $fetch = 'efetch.xml'): void
{
    // Answer each endpoint with its recorded body
    Http::fake([
        '*esearch.fcgi*' => Http::response(pubmedFixture($search)),
        '*efetch.fcgi*' => Http::response(pubmedFixture($fetch)),
    ]);
}

beforeEach(function (): void {
    // Replace real sleeping so the spacing can be asserted without waiting
    Sleep::fake();
});

it('reads the title, identifiers, journal, volume, issue, pages, date and authors', function (): void {
    // Search and read the recorded records
    fakePubmed();
    $result = (new PubmedClient)->search('mccoy lm');

    // Expect the full record, with the DOI lower-cased and each author's affiliation
    expect($result['works'][0])->toEqual(new WorkRecord(
        'Gastric bypass and weight loss.',
        '31000001',
        '10.1000/jms.2020.201',
        'Journal of Metabolic Surgery',
        '2020-06-15',
        '12',
        '3',
        '201-209',
        [
            ['name' => 'Leonard M McCoy', 'affiliation' => 'Department of Surgery, Example University.'],
            ['name' => 'Christine Chapel', 'affiliation' => null],
        ],
        meshTerms: ['Gastric Bypass', 'Weight Loss'],
    ));
});

it('reads a record with no DOI, a group author and a range of months', function (): void {
    // Search and read the recorded records
    fakePubmed();
    $record = (new PubmedClient)->search('mccoy lm')['works'][1];

    // Expect no DOI, the group name as the author, and the year with the first month and day
    expect($record->doi)->toBeNull()
        ->and($record->isIdentifiable())->toBeTrue()
        ->and($record->authors)->toBe([['name' => 'The Example Consortium', 'affiliation' => null]])
        ->and($record->publicationDate)->toBe('2019-01-01');
});

it('reads a numeric month', function (): void {
    // Search and read the recorded records
    fakePubmed();
    $record = (new PubmedClient)->search('mccoy lm')['works'][2];

    // Expect the month number kept and the day filled
    expect($record->publicationDate)->toBe('2018-03-01');
});

it('describes an article it cannot read and keeps the others', function (): void {
    // Search and read the recorded records
    fakePubmed();
    $result = (new PubmedClient)->search('mccoy lm');

    // Expect the three readable records and a problem for the article with no id and for the one with no title
    expect($result['works'])->toHaveCount(3)
        ->and($result['problems'])->toBe(['an article has no PubMed id', 'PMID 31000004 has no title']);
});

it('searches the author field and sends the tool name', function (): void {
    // Search once
    fakePubmed();
    (new PubmedClient)->search('mccoy lm');

    // Expect the search term to name the author field, and no key to be sent
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'esearch.fcgi')
        && str_contains(urldecode($request->url()), 'term=mccoy lm[Author]')
        && str_contains($request->url(), 'tool=aether-scholarly')
        && ! str_contains($request->url(), 'api_key'));
});

it('returns nothing, without a fetch, when the search matches nothing', function (): void {
    // Serve an empty search
    fakePubmed('esearch-empty.json');

    // Expect an empty result and the search as the only request
    expect((new PubmedClient)->search('nobody xx'))->toBe(['works' => [], 'problems' => []]);
    Http::assertSentCount(1);
});

it('spaces requests for the key state', function (?string $key, float $maximumSeconds): void {
    // Search, which sends a search and then a fetch
    fakePubmed();
    config(['aether-scholarly.pubmed_api_key' => $key]);
    $client = new PubmedClient;
    $client->search('mccoy lm');

    // Expect one wait before the second request, no longer than the interval and positive, and the key sent only when set
    Sleep::assertSleptTimes(1);
    Sleep::assertSlept(fn (CarbonInterval $duration): bool => $duration->totalSeconds > 0 && $duration->totalSeconds <= $maximumSeconds, 1);
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'efetch.fcgi') && str_contains($request->url(), 'api_key=') === ($key !== null));
    expect($client->interval())->toBe($key === null ? 0.34 : 0.1);
})->with([
    'without a key' => [null, 0.34],
    'with a key' => ['secret-key', 0.1],
]);

it('refuses an error response, naming its status', function (int $status): void {
    // Serve an error for the search
    Http::fake(['*' => Http::response('{}', $status)]);

    // Expect the failure to name the status
    expect(fn (): array => (new PubmedClient)->search('mccoy lm'))
        ->toThrow(SourceException::class, "PubMed answered HTTP {$status}.");
})->with(['rate limited' => 429, 'server error' => 500]);

it('refuses a search response without an id list', function (): void {
    // Serve a malformed search
    fakePubmed('esearch-malformed.json');

    // Expect the failure to say so
    expect(fn (): array => (new PubmedClient)->search('mccoy lm'))
        ->toThrow(SourceException::class, 'PubMed returned a search response without an id list.');
});

it('refuses a fetch response that is not an article set', function (string $fetch): void {
    // Serve malformed XML, and then well-formed XML of another kind
    fakePubmed('esearch.json', $fetch);

    // Expect the failure to say so
    expect(fn (): array => (new PubmedClient)->search('mccoy lm'))
        ->toThrow(SourceException::class, 'PubMed returned a response that is not a PubMed article set.');
})->with(['truncated xml' => 'efetch-malformed.xml', 'other xml' => 'esearch-empty.json']);

it('turns a connection failure into a source failure', function (): void {
    // Make the request fail to connect
    Http::fake(['*' => fn (): never => throw new ConnectionException('Connection refused')]);

    // Expect the failure to carry the reason
    expect(fn (): array => (new PubmedClient)->search('mccoy lm'))
        ->toThrow(SourceException::class, 'PubMed could not be reached: Connection refused');
});
