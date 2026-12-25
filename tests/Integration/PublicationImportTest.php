<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Statamic\Entries\Collection as StoredCollection;
use Statamic\Entries\Entry as StoredEntry;
use Statamic\Facades\Entry;

/**
 * `scholarly:import` stores a BibTeX or CSV export as candidates for one researcher.
 *
 * @command  vendor/bin/pest tests/Integration/PublicationImportTest.php
 */

/**
 * Store an entry.
 *
 * @param  string  $collection  The collection handle.
 * @param  string  $id  The entry id, also its slug.
 * @param  array<string, mixed>  $data  The entry data.
 */
function importEntry(string $collection, string $id, array $data): void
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
 * Run the import command.
 *
 * @param  string  $fixture  The file name under `tests/Fixtures/import`.
 * @param  string  $researcher  The researcher id to pass, or an empty string for none.
 * @return array{0: int, 1: string} The exit status and the output.
 */
function importRun(string $fixture, string $researcher = 'leonard'): array
{
    $arguments = ['file' => __DIR__.'/../Fixtures/import/'.$fixture];
    if ($researcher !== '') {
        $arguments['--researcher'] = $researcher;
    }

    $exit = Artisan::call('scholarly:import', $arguments);

    return [$exit, Artisan::output()];
}

/**
 * The stored publications, by title.
 *
 * @return array<string, StoredEntry> The publications.
 */
function importStored(): array
{
    $found = [];
    foreach (Entry::whereCollection('publications') as $publication) {
        if ($publication instanceof StoredEntry && is_string($publication->get('title'))) {
            $found[$publication->get('title')] = $publication;
        }
    }

    return $found;
}

beforeEach(function (): void {
    // Create the collections and one researcher
    foreach (['people', 'publications'] as $handle) {
        $collection = new StoredCollection;
        $collection->handle($handle);
        $collection->title(ucfirst($handle));
        $collection->save();
    }

    importEntry('people', 'leonard', ['title' => 'Leonard McCoy', 'scholarly_auto_approve_threshold' => 0.01]);
});

it('creates candidates from a BibTeX file for the chosen researcher, none approved', function (): void {
    // Import the BibTeX export, for a researcher with a threshold any score would pass
    [$exit, $output] = importRun('export.bib');
    $stored = importStored();

    // Expect two candidates with no score from the import source, linked to the researcher, and the two unreadable entries reported by line
    expect($exit)->toBe(0)
        ->and($output)->toContain('line 21: no title')
        ->and($output)->toContain('line 26: the entry is not closed')
        ->and($output)->toContain('Created 2, updated 0, unchanged 0. 2 could not be read.')
        ->and($stored)->toHaveCount(2)
        ->and($stored['Gastric bypass and weight loss']->get('verification_status'))->toBe('candidate')
        ->and($stored['Gastric bypass and weight loss']->get('source_apis'))->toBe(['import'])
        ->and($stored['Gastric bypass and weight loss']->get('researchers'))->toBe(['leonard'])
        ->and($stored['Gastric bypass and weight loss']->get('confidence_score'))->toBeNull();
});

it('creates candidates from a CSV file, none approved, and reports each unreadable row by line', function (): void {
    // Import the CSV export
    [$exit, $output] = importRun('export.csv');
    $stored = importStored();

    // Expect two candidates and the two bad rows reported
    expect($exit)->toBe(0)
        ->and($output)->toContain('line 4: no title')
        ->and($output)->toContain('line 5: expected 9 columns, found 2')
        ->and($stored)->toHaveCount(2)
        ->and(array_filter($stored, fn (StoredEntry $entry): bool => $entry->get('verification_status') !== 'candidate'))->toBe([]);
});

it('merges a repeat of the same file instead of adding the works twice', function (): void {
    // Import the same file twice
    importRun('export.csv');
    [, $output] = importRun('export.csv');

    // Expect nothing created the second time, and still two publications
    expect($output)->toContain('Created 0, updated 0, unchanged 2.')
        ->and(importStored())->toHaveCount(2);
});

it('merges a work into a stored publication by DOI, then PubMed id, then a similar title', function (): void {
    // Store publications that the CSV and BibTeX works match by each rule
    importEntry('publications', 'by-doi', ['title' => 'Other words entirely', 'doi' => '10.1000/jms.2020.201', 'researchers' => ['other'], 'source_apis' => ['pubmed'], 'verification_status' => 'approved']);
    importEntry('publications', 'by-title', ['title' => 'A Paper with no identifiers!', 'researchers' => ['other'], 'source_apis' => ['pubmed'], 'verification_status' => 'candidate']);

    // Import the BibTeX export
    [, $output] = importRun('export.bib');
    $stored = importStored();

    // Expect both works merged into the stored ones, which gain the researcher and the source and keep their status
    expect($output)->toContain('Created 0, updated 2, unchanged 0.')
        ->and($stored)->toHaveCount(2)
        ->and($stored['Other words entirely']->get('researchers'))->toBe(['other', 'leonard'])
        ->and($stored['Other words entirely']->get('source_apis'))->toBe(['pubmed', 'import'])
        ->and($stored['Other words entirely']->get('verification_status'))->toBe('approved')
        ->and($stored['A Paper with no identifiers!']->get('researchers'))->toBe(['other', 'leonard']);
});

it('matches by PubMed id before the title', function (): void {
    // Store a publication that has only the PubMed id the CSV row carries
    importEntry('publications', 'by-pmid', ['title' => 'Unrelated title', 'pmid' => '31000001', 'researchers' => ['other'], 'source_apis' => ['pubmed'], 'verification_status' => 'candidate']);

    // Import the CSV export
    importRun('export.csv');

    // Expect the row merged by its PubMed id, and the other row created
    expect(importStored())->toHaveCount(2)
        ->and(importStored()['Unrelated title']->get('researchers'))->toBe(['other', 'leonard']);
});

it('refuses a file that is not .bib or .csv, a missing file and an unknown researcher', function (): void {
    // Expect each refusal to say what is wrong and to store nothing
    [$wrongType, $typeOutput] = importRun('no-title.csv', 'nobody');
    expect($wrongType)->toBe(1)
        ->and($typeOutput)->toContain('Pass --researcher with the id of an existing researcher entry.');

    expect(Artisan::call('scholarly:import', ['file' => __DIR__.'/../Fixtures/import/export.txt', '--researcher' => 'leonard']))->toBe(1)
        ->and(Artisan::output())->toContain('The file must end in .bib or .csv.');

    expect(Artisan::call('scholarly:import', ['file' => __DIR__.'/../Fixtures/import/missing.csv', '--researcher' => 'leonard']))->toBe(1)
        ->and(Artisan::output())->toContain('could not be read.')
        ->and(importStored())->toBe([]);

    [$none] = importRun('export.csv', '');
    expect($none)->toBe(1);
});
