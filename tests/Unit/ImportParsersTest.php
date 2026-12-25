<?php

declare(strict_types=1);

use UAMSWeb\Aether\Scholarly\Import\BibtexParser;
use UAMSWeb\Aether\Scholarly\Import\CsvParser;
use UAMSWeb\Aether\Scholarly\Import\Names;
use UAMSWeb\Aether\Scholarly\Publications\WorkRecord;

/**
 * The BibTeX and CSV parsers read an export into works and report each unreadable entry by line.
 *
 * @command  vendor/bin/pest tests/Unit/ImportParsersTest.php
 */

/**
 * Read an import fixture.
 *
 * @param  string  $name  The file name under `tests/Fixtures/import`.
 * @return string The file's contents.
 */
function importFixture(string $name): string
{
    return file_get_contents(__DIR__.'/../Fixtures/import/'.$name) ?: throw new RuntimeException("Missing fixture {$name}.");
}

it('reads each BibTeX entry, with braces removed and the DOI resolver dropped', function (): void {
    // Parse the recorded export
    $result = (new BibtexParser)->parse(importFixture('export.bib'));

    // Expect the two readable entries in full
    expect($result->works)->toHaveCount(2)
        ->and($result->works[0])->toEqual(new WorkRecord(
            'Gastric bypass and weight loss',
            null,
            '10.1000/jms.2020.201',
            'Journal of Metabolic Surgery',
            '2020-01-01',
            '12',
            '3',
            '201--209',
            [['name' => 'Leonard M McCoy', 'affiliation' => null], ['name' => 'Christine Chapel', 'affiliation' => null]],
        ))
        ->and($result->works[1]->title)->toBe('A paper with no identifiers')
        ->and($result->works[1]->publicationDate)->toBe('2019-01-01')
        ->and($result->works[1]->doi)->toBeNull();
});

it('reports a BibTeX entry without a title and one that never closes, each with its line', function (): void {
    // Parse the recorded export
    $result = (new BibtexParser)->parse(importFixture('export.bib'));

    // Expect both problems, and the comment entry skipped without one
    expect($result->problems)->toBe(['line 21: no title', 'line 26: the entry is not closed']);
});

it('keeps reading after an entry that never closes', function (): void {
    // Put a good entry after a broken one
    $result = (new BibtexParser)->parse("@article{a,\n  title = {Broken\n@article{b,\n  title = {Whole}\n}\n");

    // Expect the broken one reported, and the whole one after it read
    expect($result->problems)->toBe(['line 1: the entry is not closed'])
        ->and(array_column(array_map(fn (WorkRecord $work): array => ['title' => $work->title], $result->works), 'title'))->toBe(['Whole']);
});

it('reads a CSV export by header, with a semicolon-separated author list', function (): void {
    // Parse the recorded export
    $result = (new CsvParser)->parse(importFixture('export.csv'));

    // Expect the first row in full and the second without identifiers
    expect($result->works)->toHaveCount(2)
        ->and($result->works[0])->toEqual(new WorkRecord(
            'Gastric bypass and weight loss',
            '31000001',
            '10.1000/jms.2020.201',
            'Journal of Metabolic Surgery',
            '2020-01-01',
            '12',
            '3',
            '201-209',
            [['name' => 'Leonard M McCoy', 'affiliation' => null], ['name' => 'Christine Chapel', 'affiliation' => null]],
        ))
        ->and($result->works[1]->pmid)->toBeNull()
        ->and($result->works[1]->doi)->toBeNull();
});

it('reports a CSV row without a title and one with the wrong number of cells, each with its line', function (): void {
    // Parse the recorded export
    $result = (new CsvParser)->parse(importFixture('export.csv'));

    // Expect both problems
    expect($result->problems)->toBe(['line 4: no title', 'line 5: expected 9 columns, found 2']);
});

it('refuses a CSV file whose header has no title column', function (): void {
    // Parse a file with no title column
    $result = (new CsvParser)->parse(importFixture('no-title.csv'));

    // Expect no works and one problem
    expect($result->works)->toBe([])
        ->and($result->problems)->toBe(['line 1: the header row has no title column']);
});

it('reads a header after a byte order mark and blank lines', function (): void {
    // Parse a file that starts with a byte order mark and a blank line
    $result = (new CsvParser)->parse("\xEF\xBB\xBF\nTITLE,year\nA paper,2021\n");

    // Expect the header matched ignoring case, with the line numbers counted from the top
    expect($result->works)->toHaveCount(1)
        ->and($result->works[0]->publicationDate)->toBe('2021-01-01');
});

it('turns author lists into given name first', function (string $list, array $expected): void {
    // Expect each form read the same way
    expect(array_column(Names::authors($list), 'name'))->toBe($expected);
})->with([
    'last first with and' => ['McCoy, Leonard M and Chapel, Christine', ['Leonard M McCoy', 'Christine Chapel']],
    'semicolons' => ['McCoy, L; Chapel, C', ['L McCoy', 'C Chapel']],
    'given first' => ['Leonard McCoy and Christine Chapel', ['Leonard McCoy', 'Christine Chapel']],
    'empty' => ['', []],
]);

it('reads a year from text and a DOI from a link', function (): void {
    // Expect the year, no year, and a bare lower-cased DOI
    expect(Names::date('c. 2019'))->toBe('2019-01-01')
        ->and(Names::date('n.d.'))->toBeNull()
        ->and(Names::doi('https://dx.doi.org/10.1000/ABC'))->toBe('10.1000/abc')
        ->and(Names::doi('  '))->toBeNull();
});
