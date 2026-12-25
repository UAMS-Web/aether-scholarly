<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Scholarly\Publications;

use Statamic\Contracts\Entries\Entry as EntryContract;
use Statamic\Facades\Entry;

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
    public const COLLECTION = 'publications';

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
     * @return ?EntryContract The matching publication, or null when none is stored.
     */
    public function find(?string $pmid, ?string $doi): ?EntryContract
    {
        // Match on the PubMed id first, then fall back to the DOI
        return $this->findBy('pmid', $pmid) ?? $this->findBy('doi', $doi === null ? null : self::normalizeDoi($doi));
    }

    /**
     * Find a publication by one identifier field.
     *
     * @param  string  $field  The identifier field to match.
     * @param  ?string  $value  The identifier, or null or empty for no match.
     * @return ?EntryContract The first publication whose field equals the value, or null.
     */
    private function findBy(string $field, ?string $value): ?EntryContract
    {
        // An absent identifier matches nothing, so a record with only a DOI skips the PubMed lookup
        if ($value === null || $value === '') {
            return null;
        }

        return Entry::query()->where('collection', self::COLLECTION)->where($field, $value)->first();
    }
}
