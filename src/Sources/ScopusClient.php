<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Scholarly\Sources;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use UAMSWeb\Aether\Scholarly\Publications\PublicationRepository;
use UAMSWeb\Aether\Scholarly\Publications\WorkRecord;

/**
 * Reads a researcher's works from the Scopus Search API by Scopus Author ID.
 *
 * The Scopus Author ID is a hard identifier, so the works it returns belong to
 * the researcher and no name matching is involved. The source needs an Elsevier
 * API key and an institutional subscription, and is off while the key is empty.
 */
final class ScopusClient
{
    /**
     * The search endpoint.
     */
    public const string BASE_URL = 'https://api.elsevier.com/content/search/scopus';

    /**
     * The most works one request returns.
     */
    public const int MAX_RESULTS = 200;

    /**
     * Whether a key is configured, so the source is on.
     *
     * @return bool True when `scopus_api_key` is a non-empty string.
     */
    public function configured(): bool
    {
        return $this->apiKey() !== null;
    }

    /**
     * Fetch the works of a Scopus author.
     *
     * @param  string  $authorId  The Scopus Author ID, digits only.
     * @return array{works: list<WorkRecord>, problems: list<string>} The works, and a description of each entry that could not be read.
     *
     * @throws SourceException When no key is configured, Scopus cannot be reached, answers with an error, or returns a payload without a result list.
     */
    public function works(string $authorId): array
    {
        $key = $this->apiKey() ?? throw new SourceException('No Scopus API key is configured.');

        // Ask Scopus for the author's works as JSON, turning a network failure into a source failure
        try {
            $response = Http::acceptJson()->timeout(30)->withHeaders(['X-ELS-APIKey' => $key])->get(self::BASE_URL, [
                'query' => 'AU-ID('.$authorId.')',
                'count' => self::MAX_RESULTS,
                'view' => 'COMPLETE',
            ]);
        } catch (ConnectionException $connectionException) {
            throw new SourceException('Scopus could not be reached: '.$connectionException->getMessage(), 0, $connectionException);
        }

        // Refuse an error response, which includes a rate limit or a missing entitlement
        if ($response->failed()) {
            throw new SourceException(sprintf('Scopus answered HTTP %d.', $response->status()));
        }

        $entries = $response->json('search-results.entry');
        if (! is_array($entries)) {
            throw new SourceException('Scopus returned a payload without a result list.');
        }

        // Read each entry, describing the ones without a title
        $works = [];
        $problems = [];
        foreach ($entries as $entry) {
            // An empty result set arrives as one entry that carries an error text
            if (! is_array($entry) || isset($entry['error'])) {
                continue;
            }

            $work = $this->record($entry, $authorId);
            if ($work instanceof WorkRecord) {
                $works[] = $work;
            } else {
                $problems[] = 'a Scopus entry has no title';
            }
        }

        return ['works' => $works, 'problems' => $problems];
    }

    /**
     * Read the configured key at the moment it is needed.
     *
     * @return ?string The key, or null when none is configured.
     */
    private function apiKey(): ?string
    {
        $key = config('aether-scholarly.scopus_api_key');

        return is_string($key) && $key !== '' ? $key : null;
    }

    /**
     * Build a record from one search entry.
     *
     * @param  array<array-key, mixed>  $entry  The decoded entry.
     * @param  string  $authorId  The Scopus Author ID the search used.
     * @return ?WorkRecord The record, or null when the entry has no title.
     */
    private function record(array $entry, string $authorId): ?WorkRecord
    {
        $title = self::text($entry['dc:title'] ?? null);
        if ($title === null) {
            return null;
        }

        // Read each author with the name Scopus gives, and any ORCID iD it cross-references
        $authors = [];
        $identifiers = ['scopus:'.$authorId];
        foreach (is_array($entry['author'] ?? null) ? $entry['author'] : [] as $author) {
            if (! is_array($author)) {
                continue;
            }

            $name = self::text($author['authname'] ?? null);
            if ($name !== null) {
                // Scopus lists affiliation ids, not names, so the first id stands for the affiliation
                $affiliations = $author['afid'] ?? null;
                $first = is_array($affiliations) ? ($affiliations[0] ?? null) : null;
                $authors[] = ['name' => $name, 'affiliation' => is_array($first) ? self::text($first['$'] ?? null) : null];
            }

            $orcid = ($author['authid'] ?? null) === $authorId ? self::text($author['orcid'] ?? null) : null;
            if ($orcid !== null) {
                $identifiers[] = 'orcid:'.$orcid;
            }
        }

        $doi = self::text($entry['prism:doi'] ?? null);
        $date = self::text($entry['prism:coverDate'] ?? null);

        return new WorkRecord(
            $title,
            self::text($entry['pubmed-id'] ?? null),
            $doi === null ? null : PublicationRepository::normalizeDoi($doi),
            self::text($entry['prism:publicationName'] ?? null),
            $date !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1 ? $date : null,
            self::text($entry['prism:volume'] ?? null),
            self::text($entry['prism:issueIdentifier'] ?? null),
            self::text($entry['prism:pageRange'] ?? null),
            $authors,
            authorIdentifiers: array_values(array_unique($identifiers)),
        );
    }

    /**
     * Read a non-empty string.
     *
     * @param  mixed  $value  The decoded value.
     * @return ?string The trimmed string, or null when the value is empty or not a string.
     */
    private static function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
