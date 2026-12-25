<?php

declare(strict_types=1);

use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use UAMSWeb\Aether\Scholarly\Publications\PublicationRepository;

/**
 * The repository finds a stored publication by PubMed id, then by DOI.
 *
 * @command  vendor/bin/pest tests/Integration/PublicationRepositoryTest.php
 */
beforeEach(function (): void {
    // Create the collection and two stored publications to look up
    Collection::make('publications')->title('Publications')->save();
    Entry::make()->collection('publications')->id('a')->slug('a')->data(['title' => 'A', 'pmid' => '111', 'doi' => '10.1000/a'])->save();
    Entry::make()->collection('publications')->id('b')->slug('b')->data(['title' => 'B', 'doi' => '10.1000/b'])->save();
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
    Collection::make('pages')->title('Pages')->save();
    Entry::make()->collection('pages')->id('p')->slug('p')->data(['title' => 'P', 'pmid' => '777'])->save();

    // Expect the lookup to stay inside the publications collection
    expect((new PublicationRepository)->find('777', null))->toBeNull();
});
