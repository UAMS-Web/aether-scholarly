<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Scholarly\Publications;

use Illuminate\Support\Collection;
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
     * The share of two titles' characters that must match for them to name one publication.
     */
    public const float TITLE_SIMILARITY = 90.0;

    /**
     * Find a stored publication whose title is the same or nearly the same.
     *
     * For a record that carries neither identifier. Titles are compared by letters and digits only,
     * so case, punctuation and spacing do not matter, and a title that matches at least
     * `TITLE_SIMILARITY` percent counts as the same.
     *
     * @param  string  $title  The title as the file wrote it.
     * @return ?StoredEntry The first similar publication, or null when none is stored.
     *
     * @throws LogicException When the host's entry query is not the Stache one.
     */
    public function findByTitle(string $title): ?StoredEntry
    {
        $wanted = self::titleKey($title);
        if ($wanted === '') {
            return null;
        }

        $query = Entry::query();
        if (! $query instanceof EntryQueryBuilder) {
            throw new LogicException('The publications lookup needs the Stache entry query builder, got '.$query::class.'.');
        }

        $query->where('collection', self::COLLECTION);
        $all = $query->get();
        foreach ($all instanceof Collection ? $all : [] as $publication) {
            $stored = $publication instanceof StoredEntry ? $publication->get('title') : null;
            if (! is_string($stored)) {
                continue;
            }

            $percent = 0.0;
            similar_text($wanted, self::titleKey($stored), $percent);
            if ($percent >= self::TITLE_SIMILARITY) {
                return $publication;
            }
        }

        return null;
    }

    /**
     * A title reduced to lowercase letters and digits.
     *
     * @param  string  $title  The title.
     * @return string The comparison key.
     */
    private static function titleKey(string $title): string
    {
        return (string) preg_replace('/[^\p{L}\p{N}]+/u', '', mb_strtolower($title));
    }

    /**
     * The stored publications that belong to a researcher.
     *
     * @param  string  $researcherId  The researcher entry id.
     * @return list<StoredEntry> The publications whose `researchers` list holds the id, in any status.
     *
     * @throws LogicException When the host's entry query is not the Stache one.
     */
    public function forResearcher(string $researcherId): array
    {
        $query = Entry::query();
        if (! $query instanceof EntryQueryBuilder) {
            throw new LogicException('The publications lookup needs the Stache entry query builder, got '.$query::class.'.');
        }

        $query->where('collection', self::COLLECTION);

        // Filter the list field in PHP, as a list is not a value the query compares
        $found = [];
        $all = $query->get();
        foreach ($all instanceof Collection ? $all : [] as $publication) {
            $researchers = $publication instanceof StoredEntry ? $publication->get('researchers') : null;
            if ($publication instanceof StoredEntry && is_array($researchers) && in_array($researcherId, $researchers, true)) {
                $found[] = $publication;
            }
        }

        return $found;
    }

    /**
     * The approved publications of a researcher, newest first.
     *
     * @param  string  $researcherId  The researcher entry id.
     * @return list<StoredEntry> The approved publications, those without a date last.
     *
     * @throws LogicException When the host's entry query is not the Stache one.
     */
    public function approvedFor(string $researcherId): array
    {
        // Keep the approved ones, dated first and newest first
        $dated = [];
        $undated = [];
        foreach ($this->forResearcher($researcherId) as $publication) {
            if ($publication->get('verification_status') !== VerificationStatus::Approved->value) {
                continue;
            }

            $date = $publication->get('publication_date');
            if (is_string($date) && $date !== '') {
                $dated[] = [$date, $publication];
            } else {
                $undated[] = $publication;
            }
        }

        usort($dated, static fn (array $a, array $b): int => strcmp($b[0], $a[0]));

        return [...array_column($dated, 1), ...$undated];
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
