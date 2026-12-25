<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Scholarly\Sources;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use UAMSWeb\Aether\Scholarly\Publications\PublicationRepository;
use UAMSWeb\Aether\Scholarly\Publications\WorkRecord;

/**
 * Reads a researcher's works from the ORCID public API.
 *
 * ORCID is the anchor identifier: the works listed under an iD belong to that
 * researcher, so no name matching is involved.
 */
final class OrcidClient
{
    /**
     * The base URL of the ORCID public API.
     */
    public const string BASE_URL = 'https://pub.orcid.org/v3.0';

    /**
     * Fetch the works listed under an ORCID iD.
     *
     * @param  string  $orcid  The ORCID iD, for example `0000-0002-1825-0097`.
     * @return list<WorkRecord> One record per work group, in the order ORCID lists them.
     *
     * @throws SourceException When ORCID cannot be reached, answers with an error, or returns a payload without a works list.
     */
    public function works(string $orcid): array
    {
        // Ask ORCID for the iD's works as JSON, turning a network failure into a source failure
        try {
            $response = Http::acceptJson()->timeout(30)->get(self::BASE_URL.'/'.rawurlencode($orcid).'/works');
        } catch (ConnectionException $connectionException) {
            throw new SourceException('ORCID could not be reached: '.$connectionException->getMessage(), 0, $connectionException);
        }

        // Refuse an error response, which includes a rate limit
        if ($response->failed()) {
            throw new SourceException(sprintf('ORCID answered HTTP %d.', $response->status()));
        }

        // Refuse a payload that has no list of work groups
        $groups = self::node($response->json(), 'group');
        if (! is_array($groups)) {
            throw new SourceException('ORCID returned a payload without a works list.');
        }

        // Read the first summary of each group, as ORCID groups the copies of one work
        $records = [];
        foreach ($groups as $group) {
            $record = $this->record(self::node($group, 'work-summary', 0));
            if ($record instanceof WorkRecord) {
                $records[] = $record;
            }
        }

        return $records;
    }

    /**
     * Build a record from one work summary.
     *
     * @param  mixed  $summary  The decoded `work-summary` object.
     * @return ?WorkRecord The record, or null when the summary has no title.
     */
    private function record(mixed $summary): ?WorkRecord
    {
        // A work without a title cannot be reviewed, so it is dropped
        $title = self::text($summary, 'title', 'title', 'value');
        if ($title === null) {
            return null;
        }

        // Read the identifiers ORCID lists as type and value pairs
        $pmid = null;
        $doi = null;
        $identifiers = self::node($summary, 'external-ids', 'external-id');
        foreach (is_array($identifiers) ? $identifiers : [] as $identifier) {
            $type = self::text($identifier, 'external-id-type');
            $value = self::text($identifier, 'external-id-value');
            if ($value === null) {
                continue;
            }

            if ($type === 'pmid') {
                $pmid ??= $value;
            } elseif ($type === 'doi') {
                $doi ??= self::normalizeDoi($value);
            }
        }

        return new WorkRecord($title, $pmid, $doi, self::text($summary, 'journal-title', 'value'), $this->date($summary));
    }

    /**
     * Read a work's publication date, filling a missing month or day with the first.
     *
     * @param  mixed  $summary  The decoded `work-summary` object.
     * @return ?string The date as `YYYY-MM-DD`, or null when the work has no year.
     */
    private function date(mixed $summary): ?string
    {
        // Without a year there is no date to store
        $year = self::text($summary, 'publication-date', 'year', 'value');
        if ($year === null) {
            return null;
        }

        $month = self::text($summary, 'publication-date', 'month', 'value') ?? '01';
        $day = self::text($summary, 'publication-date', 'day', 'value') ?? '01';

        return sprintf('%s-%s-%s', $year, $month, $day);
    }

    /**
     * Normalize a DOI, dropping a resolver prefix some records carry.
     *
     * @param  string  $doi  The DOI as ORCID reported it.
     * @return string The bare, lower-cased DOI.
     */
    private static function normalizeDoi(string $doi): string
    {
        return PublicationRepository::normalizeDoi((string) preg_replace('#^https?://(dx\.)?doi\.org/#i', '', trim($doi)));
    }

    /**
     * Follow a path of keys through decoded JSON.
     *
     * @param  mixed  $data  The decoded JSON.
     * @param  string|int  ...$path  The keys to follow.
     * @return mixed The value at the path, or null when any step is missing.
     */
    private static function node(mixed $data, string|int ...$path): mixed
    {
        // Stop at the first step that is not an array holding the key
        foreach ($path as $key) {
            if (! is_array($data) || ! array_key_exists($key, $data)) {
                return null;
            }

            $data = $data[$key];
        }

        return $data;
    }

    /**
     * Read a non-empty string at a path of keys.
     *
     * @param  mixed  $data  The decoded JSON.
     * @param  string  ...$path  The keys to follow.
     * @return ?string The trimmed string, or null when the path is missing, empty or not a string.
     */
    private static function text(mixed $data, string ...$path): ?string
    {
        $value = self::node($data, ...$path);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
