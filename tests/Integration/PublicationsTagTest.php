<?php

declare(strict_types=1);

use Statamic\Entries\Collection as StoredCollection;
use Statamic\Entries\Entry as StoredEntry;
use Statamic\Facades\Antlers;

/**
 * `{{ scholarly:publications }}` lists a researcher's approved publications.
 *
 * @command  vendor/bin/pest tests/Integration/PublicationsTagTest.php
 */

/**
 * Store a collection.
 *
 * @param  string  $handle  The collection handle.
 */
function tagTestCollection(string $handle): void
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
 * @param  ?string  $slug  The entry slug, the id when null.
 */
function tagTestEntry(string $collection, string $id, array $data, ?string $slug = null): void
{
    // Build and save one step at a time, as the setters return untyped values
    $entry = new StoredEntry;
    $entry->collection($collection);
    $entry->id($id);
    $entry->slug($slug ?? $id);
    $entry->data($data);
    $entry->save();
}

/**
 * Render a tag call, one `title` per publication joined by commas.
 *
 * @param  string  $parameters  The tag parameters.
 * @return string The titles in order, or `none` for the no-results content.
 */
function renderPublications(string $parameters): string
{
    // Render the pair, with `none` as its no-results content
    $template = '{{ scholarly:publications '.$parameters.' }}{{ if no_results }}none{{ else }}{{ title }},{{ /if }}{{ /scholarly:publications }}';

    return trim((string) Antlers::parse($template, [], true));
}

beforeEach(function (): void {
    // Store two researchers and one publication per status for the first, with dates out of order
    tagTestCollection('people');
    tagTestCollection('publications');
    tagTestEntry('people', 'ada-id', ['title' => 'Ada'], 'ada-lovelace');
    tagTestEntry('people', 'grace-id', ['title' => 'Grace']);
    tagTestEntry('publications', 'old', ['title' => 'Old', 'publication_date' => '2015-03-01', 'verification_status' => 'approved', 'researchers' => ['ada-id']]);
    tagTestEntry('publications', 'new', ['title' => 'New', 'publication_date' => '2022-09-10', 'verification_status' => 'approved', 'researchers' => ['ada-id']]);
    tagTestEntry('publications', 'mid', ['title' => 'Mid', 'publication_date' => '2019-05-05', 'verification_status' => 'approved', 'researchers' => ['ada-id', 'grace-id']]);
    tagTestEntry('publications', 'undated', ['title' => 'Undated', 'verification_status' => 'approved', 'researchers' => ['ada-id']]);
    tagTestEntry('publications', 'candidate-id', ['title' => 'Candidate', 'publication_date' => '2023-01-01', 'verification_status' => 'candidate', 'researchers' => ['ada-id']]);
    tagTestEntry('publications', 'rej', ['title' => 'Rejected', 'publication_date' => '2023-02-01', 'verification_status' => 'rejected', 'researchers' => ['ada-id']]);
    tagTestEntry('publications', 'unstated', ['title' => 'No status', 'publication_date' => '2023-03-01', 'researchers' => ['ada-id']]);
    tagTestEntry('publications', 'other', ['title' => 'Other', 'publication_date' => '2023-04-01', 'verification_status' => 'approved', 'researchers' => ['grace-id']]);
});

it('returns only the approved publications of the researcher, newest first, undated last', function (): void {
    // Expect candidate, rejected, status-less and other researchers' publications to be absent
    expect(renderPublications('researcher="ada-id"'))->toBe('New,Mid,Old,Undated,');
});

it('finds the researcher by slug as well as by id', function (): void {
    // Expect the same list through the slug, and the other researcher's own list through the id
    expect(renderPublications('researcher="ada-lovelace"'))->toBe('New,Mid,Old,Undated,')
        ->and(renderPublications('researcher="grace-id"'))->toBe('Other,Mid,');
});

it('limits and sorts as the parameters say', function (string $parameters, string $expected): void {
    // Expect the stated order and count
    expect(renderPublications('researcher="ada-id" '.$parameters))->toBe($expected);
})->with([
    'limit' => ['limit="2"', 'New,Mid,'],
    'ascending date' => ['sort="publication_date:asc"', 'Old,Mid,New,Undated,'],
    'title ascending' => ['sort="title:asc"', 'Mid,New,Old,Undated,'],
    'unknown field falls back to the default' => ['sort="abstract:asc"', 'New,Mid,Old,Undated,'],
    'unknown direction falls back to the default' => ['sort="publication_date:sideways"', 'New,Mid,Old,Undated,'],
    'zero limit means no limit' => ['limit="0"', 'New,Mid,Old,Undated,'],
    'sort and limit' => ['sort="publication_date:asc" limit="1"', 'Old,'],
]);

it('returns nothing for an unknown, empty or missing researcher', function (string $parameters): void {
    // Expect the no-results content, never another researcher's list
    expect(renderPublications($parameters))->toBe('none');
})->with([
    'unknown' => 'researcher="nobody"',
    'empty' => 'researcher=""',
    'missing' => '',
    'a publication id' => 'researcher="old"',
]);

it('returns only the fields a template needs', function (): void {
    // Store a publication with every field and an extra one
    tagTestEntry('publications', 'full', ['title' => 'Full', 'journal' => 'Nature', 'doi' => '10.1/x', 'pmid' => '7', 'abstract' => 'hidden', 'publication_date' => '2030-01-01', 'verification_status' => 'approved', 'researchers' => ['grace-id']]);

    // Render the fields, including one that must not be exposed
    $rendered = Antlers::parse('{{ scholarly:publications researcher="grace-id" limit="1" }}{{ journal }}|{{ doi }}|{{ pmid }}|[{{ abstract }}]{{ /scholarly:publications }}', [], true);

    // Expect the abstract to be absent
    expect(trim((string) $rendered))->toBe('Nature|10.1/x|7|[]');
});
