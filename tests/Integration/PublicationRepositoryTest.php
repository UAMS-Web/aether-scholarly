<?php

declare(strict_types=1);

use Statamic\Entries\Collection as StoredCollection;
use Statamic\Entries\Entry as StoredEntry;
use UAMSWeb\Aether\Scholarly\Publications\PublicationRepository;

/**
 * Store a collection with the handle, as the host's content would hold it.
 *
 * @param  string  $handle  The collection handle.
 */
function repositoryTestCollection(string $handle): void
{
    // Build and save the collection one step at a time, as its setters return untyped values
    $collection = new StoredCollection;
    $collection->handle($handle);
    $collection->title(ucfirst($handle));
    $collection->save();
}

/**
 * Store an entry in a collection.
 *
 * @param  string  $collection  The collection handle.
 * @param  string  $id  The entry id, also used as its slug.
 * @param  array<string, string>  $data  The entry data.
 */
function repositoryTestEntry(string $collection, string $id, array $data): void
{
    // Build and save the entry one step at a time, as its setters return untyped values
    $entry = new StoredEntry;
    $entry->collection($collection);
    $entry->id($id);
    $entry->slug($id);
    $entry->data($data);
    $entry->save();
}

/**
 * The repository finds a stored publication by PubMed id, then by DOI.
 *
 * @command  vendor/bin/pest tests/Integration/PublicationRepositoryTest.php
 */
beforeEach(function (): void {
    // Create the collection and two stored publications to look up
    repositoryTestCollection('publications');
    repositoryTestEntry('publications', 'a', ['title' => 'A', 'pmid' => '111', 'doi' => '10.1000/a']);
    repositoryTestEntry('publications', 'b', ['title' => 'B', 'doi' => '10.1000/b']);
});

it('finds a publication by PubMed id', function (): void {
    // Expect the stored entry for the id
    expect((new PublicationRepository)->find('111', null)?->id())->toBe('a');
});

it('prefers the PubMed id over the DOI when they name different publications', function (): void {
    // Expect the PubMed id's publication, not the DOI's
    expect((new PublicationRepository)->find('111', '10.1000/b')?->id())->toBe('a');
});

it('falls back to the DOI when the PubMed id is unknown or absent', function (?string $pmid): void {
    // Expect the DOI's publication
    expect((new PublicationRepository)->find($pmid, '10.1000/b')?->id())->toBe('b');
})->with(['unknown id' => '999', 'no id' => null, 'empty id' => '']);

it('matches a DOI regardless of the case a source reported', function (): void {
    // Expect a mixed-case DOI to find the stored lower-case one
    expect((new PublicationRepository)->find(null, ' 10.1000/B ')?->id())->toBe('b');
});

it('returns nothing for an unknown pair and for no identifiers', function (?string $pmid, ?string $doi): void {
    // Expect no publication
    expect((new PublicationRepository)->find($pmid, $doi))->toBeNull();
})->with([
    'unknown pair' => ['999', '10.1000/zzz'],
    'no identifiers' => [null, null],
    'empty identifiers' => ['', ''],
]);

it('ignores an entry of another collection that carries the same identifier', function (): void {
    // Store a decoy in another collection
    repositoryTestCollection('pages');
    repositoryTestEntry('pages', 'p', ['title' => 'P', 'pmid' => '777']);

    // Expect the lookup to stay inside the publications collection
    expect((new PublicationRepository)->find('777', null))->toBeNull();
});
