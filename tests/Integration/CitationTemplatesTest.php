<?php

declare(strict_types=1);

use Statamic\Entries\Collection as StoredCollection;
use Statamic\Entries\Entry as StoredEntry;
use Statamic\Facades\Antlers;
use Statamic\Facades\Entry;

/**
 * `scholarly_citation` and `{{ scholarly:feed }}` give a site formatted citations and a JSON list.
 *
 * @command  vendor/bin/pest tests/Integration/CitationTemplatesTest.php
 */

/**
 * Store an entry.
 *
 * @param  string  $collection  The collection handle.
 * @param  string  $id  The entry id, also its slug.
 * @param  array<string, mixed>  $data  The entry data.
 */
function citedEntry(string $collection, string $id, array $data): void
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
 * Render a tag call and decode its JSON.
 *
 * @param  string  $parameters  The tag parameters.
 * @return list<array<mixed>> The rows.
 */
function renderedFeed(string $parameters): array
{
    $decoded = json_decode(trim((string) Antlers::parse('{{ scholarly:feed '.$parameters.' }}', [], true)), true, flags: JSON_THROW_ON_ERROR);
    expect($decoded)->toBeArray();

    // Keep each row as a map, which the feed always prints
    $rows = [];
    foreach (is_array($decoded) ? $decoded : [] as $row) {
        $rows[] = is_array($row) ? $row : throw new RuntimeException('The feed held a row that is not an object.');
    }

    return $rows;
}

beforeEach(function (): void {
    // One researcher with two approved publications, a candidate and another researcher's
    foreach (['people', 'publications'] as $handle) {
        $collection = new StoredCollection;
        $collection->handle($handle);
        $collection->title(ucfirst($handle));
        $collection->save();
    }

    citedEntry('people', 'ada', ['title' => 'Ada']);
    citedEntry('people', 'grace', ['title' => 'Grace']);
    citedEntry('publications', 'new', [
        'title' => 'Gastric bypass <b>and</b> weight loss',
        'authors' => [['name' => 'Leonard M McCoy', 'affiliation' => null], ['name' => 'Christine Chapel', 'affiliation' => null]],
        'journal' => 'Journal of Metabolic Surgery',
        'publication_date' => '2020-05-01',
        'volume' => '12',
        'issue' => '3',
        'pages' => '201-209',
        'doi' => '10.1000/jms.2020.201',
        'pmid' => '31000001',
        'verification_status' => 'approved',
        'researchers' => ['ada'],
    ]);
    citedEntry('publications', 'old', ['title' => 'An older paper', 'publication_date' => '2015-01-01', 'verification_status' => 'approved', 'researchers' => ['ada']]);
    citedEntry('publications', 'candidate-id', ['title' => 'A candidate', 'verification_status' => 'candidate', 'researchers' => ['ada']]);
    citedEntry('publications', 'other', ['title' => 'Someone else', 'verification_status' => 'approved', 'researchers' => ['grace']]);
});

it('formats a publication in a template with the modifier, in each style', function (string $modifier, string $expected): void {
    // Render the modifier over a publication array
    $data = ['title' => 'Does it work?', 'authors' => [['name' => 'Ada Lovelace', 'affiliation' => null]], 'publication_date' => '2021-01-01', 'journal' => 'Notes'];

    // Expect the citation in the style
    expect(trim((string) Antlers::parse('{{ publication | '.$modifier.' }}', ['publication' => $data], true)))->toBe($expected);
})->with([
    'default is apa' => ['scholarly_citation', 'Lovelace, A. (2021). Does it work? Notes.'],
    'ama' => ['scholarly_citation:ama', 'Lovelace A. Does it work? Notes. 2021.'],
    'vancouver' => ['scholarly_citation:vancouver', 'Lovelace A. Does it work? Notes. 2021.'],
]);

it('formats a stored entry, and leaves other values and unknown styles alone', function (): void {
    // Render over an entry, a string and a style that does not exist
    $entry = Entry::find('old');
    $apa = trim((string) Antlers::parse('{{ publication | scholarly_citation:apa }}', ['publication' => $entry], true));
    $plain = trim((string) Antlers::parse('{{ value | scholarly_citation }}', ['value' => 'just text'], true));
    $unknown = trim((string) Antlers::parse('{{ value | scholarly_citation:mla }}', ['value' => ['title' => 'T']], true));

    // Expect the entry cited, the string unchanged, and the array not cited
    expect($apa)->toBe('(2015). An older paper.')
        ->and($plain)->toBe('just text')
        ->and($unknown)->not->toContain('(n.d.)');
});

it('returns the approved publications of one researcher as JSON with the three formatted values', function (): void {
    // Render the feed for the researcher
    $rows = renderedFeed('researcher="ada" style="ama"');

    // Expect the two approved, newest first, with the formatted values and only the documented fields
    expect($rows)->toHaveCount(2)
        ->and($rows[0]['title'])->toBe('Gastric bypass <b>and</b> weight loss')
        ->and($rows[0]['doi_url'])->toBe('https://doi.org/10.1000/jms.2020.201')
        ->and($rows[0]['formatted_authors'])->toBe('McCoy LM, Chapel C')
        ->and($rows[0]['citation'])->toBe('McCoy LM, Chapel C. Gastric bypass <b>and</b> weight loss. Journal of Metabolic Surgery. 2020;12(3):201-209. doi:10.1000/jms.2020.201')
        ->and($rows[0]['pmid'])->toBe('31000001')
        ->and(array_keys($rows[0]))->toBe(['title', 'journal', 'publication_date', 'authors', 'doi', 'pmid', 'external_urls', 'doi_url', 'formatted_authors', 'citation'])
        ->and($rows[1]['title'])->toBe('An older paper')
        ->and($rows[1]['doi_url'])->toBeNull()
        ->and($rows[1]['citation'])->toBe('An older paper. 2015.');
});

it('defaults the feed to APA and honors sort and limit', function (): void {
    // Render with no style, then ascending with a limit
    $default = renderedFeed('researcher="ada"');
    $oldest = renderedFeed('researcher="ada" sort="publication_date:asc" limit="1"');

    // Expect APA citations, and the oldest only
    expect($default[1]['citation'])->toBe('(2015). An older paper.')
        ->and($oldest)->toHaveCount(1)
        ->and($oldest[0]['title'])->toBe('An older paper');
});

it('escapes markup characters so the feed is safe inside a script element', function (): void {
    // Render the raw text
    $raw = trim((string) Antlers::parse('{{ scholarly:feed researcher="ada" }}', [], true));

    // Expect no literal angle bracket
    expect($raw)->not->toContain('<b>')
        ->and($raw)->toContain('\u003Cb\u003E');
});

it('returns an empty list for an unknown researcher, an empty one, a style it does not know and one with nothing approved', function (string $parameters): void {
    // Expect an empty JSON list, never another researcher's work
    expect(renderedFeed($parameters))->toBe([]);
})->with([
    'unknown researcher' => 'researcher="nobody"',
    'missing researcher' => '',
    'unknown style' => 'researcher="ada" style="mla"',
    'a publication id' => 'researcher="new"',
]);
