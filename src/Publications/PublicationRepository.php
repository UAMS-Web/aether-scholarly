<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Scholarly\Publications;

use LogicException;
use Statamic\Entries\Entry as StoredEntry;
use Statamic\Facades\Entry;
use Statamic\Stache\Query\EntryQueryBuilder;

/**
 * Finds publications in the add-on's `publications` collection.
 *
 * The fetch sources share one deduplication rule: a publication is the same as a
 * stored one when the PubMed id matches, and otherwise when the DOI matches.
 */
final class PublicationRepository
{
    /**
     * The handle of the collection the add-on owns.
     */
    public const string COLLECTION = 'publications';

    /**
     * Normalize a DOI for storage and comparison.
     *
     * DOIs are case-insensitive, so two sources that report the same DOI in
     * different cases name one publication.
     *
     * @param  string  $doi  The DOI as a source reported it.
     * @return string The DOI trimmed and lowercased.
     */
    public static function normalizeDoi(string $doi): string
    {
        return strtolower(trim($doi));
    }

    /**
     * Find the stored publication a source's record refers to.
     *
     * @param  ?string  $pmid  The PubMed id, or null when the source has none.
     * @param  ?string  $doi  The DOI, or null when the source has none.
     * @return ?StoredEntry The matching publication, or null when none is stored.
     */
    public function find(?string $pmid, ?string $doi): ?StoredEntry
    {
        // Match on the PubMed id first, then fall back to the DOI
        return $this->findBy('pmid', $pmid) ?? $this->findBy('doi', $doi === null ? null : self::normalizeDoi($doi));
    }

    /**
     * Find a publication by one identifier field.
     *
     * @param  string  $field  The identifier field to match.
     * @param  ?string  $value  The identifier, or null or empty for no match.
     * @return ?StoredEntry The first publication whose field equals the value, or null.
     *
     * @throws LogicException When the host's entry query is not the Stache one.
     */
    private function findBy(string $field, ?string $value): ?StoredEntry
    {
        // An absent identifier matches nothing, so a record with only a DOI skips the PubMed lookup
        if ($value === null || $value === '') {
            return null;
        }

        // Query the publications collection for the first entry whose field equals the value
        $query = Entry::query();
        if (! $query instanceof EntryQueryBuilder) {
            throw new LogicException('The publications lookup needs the Stache entry query builder, got '.$query::class.'.');
        }

        $query->where('collection', self::COLLECTION);
        $query->where($field, $value);

        $found = $query->first();

        // Return only an entry, so a driver that yields another shape reads as no match
        return $found instanceof StoredEntry ? $found : null;
    }
}
