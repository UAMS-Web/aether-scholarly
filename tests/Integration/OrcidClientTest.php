<?php

declare(strict_types=1);

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use UAMSWeb\Aether\Scholarly\Publications\WorkRecord;
use UAMSWeb\Aether\Scholarly\Sources\OrcidClient;
use UAMSWeb\Aether\Scholarly\Sources\SourceException;

/**
 * The ORCID client turns a works response into records.
 *
 * @command  vendor/bin/pest tests/Integration/OrcidClientTest.php
 */
const ORCID_WORKS_URL = 'https://pub.orcid.org/v3.0/0000-0002-1825-0097/works';

it('reads the title, identifiers, journal and date of each work', function (): void {
    // Serve the recorded response
    Http::fake([ORCID_WORKS_URL => Http::response((string) file_get_contents(__DIR__.'/../Fixtures/orcid/works.json'))]);

    // Fetch the works
    $works = (new OrcidClient)->works('0000-0002-1825-0097');

    // Expect the work with both identifiers, with the DOI lower-cased
    expect($works[0])->toEqual(new WorkRecord('Obesity surgery outcomes at ten years', '34000001', '10.1000/abc.001', 'Annals of Surgery', '2021-06-15'));
});

it('reads a work that has only a DOI, dropping the resolver prefix and filling the date', function (): void {
    // Serve the recorded response
    Http::fake([ORCID_WORKS_URL => Http::response((string) file_get_contents(__DIR__.'/../Fixtures/orcid/works.json'))]);

    // Fetch the works
    $works = (new OrcidClient)->works('0000-0002-1825-0097');

    // Expect the DOI-only work, with the month and day filled and no PubMed id
    expect($works[1])->toEqual(new WorkRecord('A work known only by its DOI', null, '10.1000/only.doi', null, '2019-01-01'))
        ->and($works[1]->isIdentifiable())->toBeTrue();
});

it('keeps a work without identifiers but marks it as not identifiable, and drops a work without a title', function (): void {
    // Serve the recorded response
    Http::fake([ORCID_WORKS_URL => Http::response((string) file_get_contents(__DIR__.'/../Fixtures/orcid/works.json'))]);

    // Fetch the works
    $works = (new OrcidClient)->works('0000-0002-1825-0097');

    // Expect three records: the untitled work is gone, the identifier-less one cannot be deduplicated
    expect($works)->toHaveCount(3)
        ->and($works[2]->title)->toBe('A work with no identifiers')
        ->and($works[2]->isIdentifiable())->toBeFalse()
        ->and($works[2]->publicationDate)->toBeNull();
});

it('refuses an error response, naming its status', function (int $status): void {
    // Serve an error
    Http::fake([ORCID_WORKS_URL => Http::response('{}', $status)]);

    // Expect the failure to name the status
    expect(fn (): array => (new OrcidClient)->works('0000-0002-1825-0097'))
        ->toThrow(SourceException::class, "ORCID answered HTTP {$status}.");
})->with(['not found' => 404, 'rate limited' => 429, 'server error' => 500]);

it('refuses a payload without a works list', function (string $body): void {
    // Serve the payload
    Http::fake([ORCID_WORKS_URL => Http::response($body)]);

    // Expect the failure to say the payload was unusable
    expect(fn (): array => (new OrcidClient)->works('0000-0002-1825-0097'))
        ->toThrow(SourceException::class, 'ORCID returned a payload without a works list.');
})->with([
    'group is a string' => fn (): string => (string) file_get_contents(__DIR__.'/../Fixtures/orcid/malformed.json'),
    'not JSON' => 'this is not json',
    'empty body' => '',
]);

it('turns a connection failure into a source failure', function (): void {
    // Make the request fail to connect
    Http::fake([ORCID_WORKS_URL => fn (): never => throw new ConnectionException('Connection refused')]);

    // Expect the failure to carry the reason
    expect(fn (): array => (new OrcidClient)->works('0000-0002-1825-0097'))
        ->toThrow(SourceException::class, 'ORCID could not be reached: Connection refused');
});
