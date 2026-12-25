<?php

declare(strict_types=1);

use Statamic\Entries\Collection as StoredCollection;
use Statamic\Entries\Entry as StoredEntry;
use Statamic\Facades\Entry;
use Statamic\Facades\Fieldset;
use Statamic\Fields\Field;
use UAMSWeb\Aether\Scholarly\Fieldtypes\ConfidenceFieldtype;
use UAMSWeb\Aether\Scholarly\Fieldtypes\PublicationsFieldtype;

/**
 * The `scholarly_publications` fieldtype summarizes a researcher's approved publications and stores nothing.
 *
 * @command  vendor/bin/pest tests/Integration/PublicationsFieldtypeTest.php
 */

/**
 * Store an entry and return it.
 *
 * @param  string  $collection  The collection handle.
 * @param  string  $id  The entry id, also its slug.
 * @param  array<string, mixed>  $data  The entry data.
 * @return StoredEntry The saved entry.
 */
function fieldtypeEntry(string $collection, string $id, array $data): StoredEntry
{
    // Build and save one step at a time, as the setters return untyped values
    $entry = new StoredEntry;
    $entry->collection($collection);
    $entry->id($id);
    $entry->slug($id);
    $entry->data($data);
    $entry->save();

    return $entry;
}

/**
 * The fieldtype as a researcher entry's field.
 *
 * @param  ?StoredEntry  $researcher  The entry the field belongs to, or null for a new entry.
 * @return PublicationsFieldtype The fieldtype.
 */
function publicationsFieldtype(?StoredEntry $researcher): PublicationsFieldtype
{
    $field = new Field('scholarly_publications', ['type' => 'scholarly_publications']);
    if ($researcher instanceof StoredEntry) {
        $field->setParent($researcher);
    }

    $fieldtype = $field->fieldtype();
    expect($fieldtype)->toBeInstanceOf(PublicationsFieldtype::class);

    return $fieldtype instanceof PublicationsFieldtype ? $fieldtype : throw new RuntimeException('The field did not resolve to the fieldtype.');
}

beforeEach(function (): void {
    // Two researchers; the first has seven approved publications and others in every other state
    foreach (['people', 'publications'] as $handle) {
        $collection = new StoredCollection;
        $collection->handle($handle);
        $collection->title(ucfirst($handle));
        $collection->save();
    }

    fieldtypeEntry('people', 'ada', ['title' => 'Ada']);
    fieldtypeEntry('people', 'grace', ['title' => 'Grace']);
    foreach (range(1, 7) as $year) {
        fieldtypeEntry('publications', 'p'.$year, ['title' => 'Paper '.$year, 'journal' => 'Notes', 'publication_date' => (2010 + $year).'-01-01', 'verification_status' => 'approved', 'researchers' => ['ada']]);
    }

    fieldtypeEntry('publications', 'undated', ['title' => 'Undated', 'verification_status' => 'approved', 'researchers' => ['ada']]);
    fieldtypeEntry('publications', 'pending-id', ['title' => 'A candidate', 'publication_date' => '2030-01-01', 'verification_status' => 'candidate', 'researchers' => ['ada']]);
    fieldtypeEntry('publications', 'rej', ['title' => 'Rejected', 'publication_date' => '2031-01-01', 'verification_status' => 'rejected', 'researchers' => ['ada']]);
    fieldtypeEntry('publications', 'other', ['title' => 'Grace paper', 'publication_date' => '2032-01-01', 'verification_status' => 'approved', 'researchers' => ['grace']]);
});

it('counts the approved publications and lists the five most recent, newest first', function (): void {
    // Load the data for the first researcher
    $meta = publicationsFieldtype(Entry::find('ada') instanceof StoredEntry ? Entry::find('ada') : null)->preload();

    // Expect eight approved (seven dated, one undated), the five newest titles with journal and year, and the listing link
    expect($meta['count'])->toBe(8)
        ->and(array_column($meta['recent'], 'title'))->toBe(['Paper 7', 'Paper 6', 'Paper 5', 'Paper 4', 'Paper 3'])
        ->and($meta['recent'][0])->toBe(['title' => 'Paper 7', 'journal' => 'Notes', 'year' => '2017'])
        ->and($meta['url'])->toContain('collections/publications');
});

it('leaves out candidates, rejected publications and other researchers', function (): void {
    // Load the data for each researcher
    $ada = publicationsFieldtype(Entry::find('ada') instanceof StoredEntry ? Entry::find('ada') : null)->preload();
    $grace = publicationsFieldtype(Entry::find('grace') instanceof StoredEntry ? Entry::find('grace') : null)->preload();

    // Expect none of the other states in the list, and the other researcher's own one
    expect(array_column($ada['recent'], 'title'))->not->toContain('A candidate')
        ->and(array_column($ada['recent'], 'title'))->not->toContain('Rejected')
        ->and(array_column($ada['recent'], 'title'))->not->toContain('Grace paper')
        ->and($grace['count'])->toBe(1)
        ->and($grace['recent'][0]['title'])->toBe('Grace paper');
});

it('lists an undated publication last and shows nothing for a new entry', function (): void {
    // A researcher with only an undated work, and a field with no entry
    fieldtypeEntry('people', 'newbie', ['title' => 'Newbie']);
    fieldtypeEntry('publications', 'u2', ['title' => 'Old note', 'verification_status' => 'approved', 'researchers' => ['newbie']]);
    $newbie = publicationsFieldtype(Entry::find('newbie') instanceof StoredEntry ? Entry::find('newbie') : null)->preload();
    $none = publicationsFieldtype(null)->preload();

    // Expect the undated work with no year, and zero for the field with no entry
    expect($newbie['recent'][0])->toBe(['title' => 'Old note', 'journal' => null, 'year' => null])
        ->and($none['count'])->toBe(0)
        ->and($none['recent'])->toBe([]);
});

it('stores nothing and sends no value to the Control Panel', function (): void {
    // Expect null both ways, whatever is submitted or stored
    $fieldtype = publicationsFieldtype(null);
    expect(json_encode($fieldtype->process('anything')))->toBe('null')
        ->and(json_encode($fieldtype->preProcess(['x'])))->toBe('null');
});

it('is registered with its handle and offered in the researcher fieldset', function (): void {
    // Read the fieldset the add-on offers
    $fieldset = Fieldset::find('scholarly::researcher');
    expect($fieldset)->not->toBeNull();
    $field = $fieldset?->fields()->all()->get('scholarly_publications');

    // Expect the handle, and the field in the fieldset
    expect(PublicationsFieldtype::handle())->toBe('scholarly_publications')
        ->and($field instanceof Field ? $field->type() : null)->toBe('scholarly_publications');
});

it('keeps a stored confidence breakdown as it is, and drops anything that is not one', function (): void {
    // The fieldtype as a field of a publication
    $field = new Field('confidence_breakdown', ['type' => 'scholarly_confidence']);
    $fieldtype = $field->fieldtype();
    if (! $fieldtype instanceof ConfidenceFieldtype) {
        throw new RuntimeException('The field did not resolve to the fieldtype.');
    }

    $breakdown = ['band' => 'queue', 'anchored' => false, 'signals' => []];

    // Expect a breakdown to pass through both ways, so saving in the Control Panel does not change it, and other values to become null
    expect(json_encode($fieldtype->preProcess($breakdown)))->toBe(json_encode($breakdown))
        ->and(json_encode($fieldtype->process($breakdown)))->toBe(json_encode($breakdown))
        ->and(json_encode($fieldtype->preProcess('text')))->toBe('null')
        ->and(json_encode($fieldtype->process(null)))->toBe('null');
});
