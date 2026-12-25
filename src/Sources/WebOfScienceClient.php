<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Scholarly\Sources;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use UAMSWeb\Aether\Scholarly\Publications\PublicationRepository;
use UAMSWeb\Aether\Scholarly\Publications\WorkRecord;

/**
 * Reads a researcher's works from the Web of Science Starter API by ResearcherID.
 *
 * The ResearcherID is a hard identifier, so the works it returns belong to the
 * researcher and no name matching is involved. The source needs a Clarivate API
 * key and an institutional subscription, and is off while the key is empty.
 */
final class WebOfScienceClient
{
    /**
     * The documents endpoint.
     */
    public const string BASE_URL = 'https://api.clarivate.com/apis/wos-starter/v1/documents';

    /**
     * The works one request returns, which is the most the Starter API allows a page.
     */
    public const int PAGE_SIZE = 50;

    /**
     * The most pages one fetch reads, so a runaway response ends.
     */
    public const int MAX_PAGES = 4;

    /**
     * Whether a key is configured, so the source is on.
     *
     * @return bool True when `wos_api_key` is a non-empty string.
     */
    public function configured(): bool
    {
        return $this->apiKey() !== null;
    }

    /**
     * Fetch the works of a ResearcherID.
     *
     * @param  string  $researcherId  The ResearcherID, for example `A-1234-2008`.
     * @return array{works: list<WorkRecord>, problems: list<string>} The works, and a description of each hit that could not be read.
     *
     * @throws SourceException When no key is configured, Web of Science cannot be reached, answers with an error, or returns a payload without a hit list.
     */
    public function works(string $researcherId): array
    {
        $key = $this->apiKey() ?? throw new SourceException('No Web of Science API key is configured.');

        // Read pages until the reported total is reached or the page limit ends the fetch
        $works = [];
        $problems = [];
        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            try {
                $response = Http::acceptJson()->timeout(30)->withHeaders(['X-ApiKey' => $key])->get(self::BASE_URL, [
                    'q' => 'AI=('.$researcherId.')',
                    'limit' => self::PAGE_SIZE,
                    'page' => $page,
                ]);
            } catch (ConnectionException $connectionException) {
                throw new SourceException('Web of Science could not be reached: '.$connectionException->getMessage(), 0, $connectionException);
            }

            // Refuse an error response, which includes a rate limit or a missing entitlement
            if ($response->failed()) {
                throw new SourceException(sprintf('Web of Science answered HTTP %d.', $response->status()));
            }

            $hits = $response->json('hits');
            if (! is_array($hits)) {
                throw new SourceException('Web of Science returned a payload without a hit list.');
            }

            foreach ($hits as $hit) {
                $work = is_array($hit) ? $this->record($hit, $researcherId) : null;
                if ($work instanceof WorkRecord) {
                    $works[] = $work;
                } else {
                    $problems[] = 'a Web of Science hit has no title';
                }
            }

            // Stop once the pages read hold the reported total, or a page comes back empty
            $total = $response->json('metadata.total');
            if ($hits === [] || ! is_int($total) || $page * self::PAGE_SIZE >= $total) {
                break;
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
        $key = config('aether-scholarly.wos_api_key');

        return is_string($key) && $key !== '' ? $key : null;
    }

    /**
     * Build a record from one hit.
     *
     * @param  array<array-key, mixed>  $hit  The decoded hit.
     * @param  string  $researcherId  The ResearcherID the search used.
     * @return ?WorkRecord The record, or null when the hit has no title.
     */
    private function record(array $hit, string $researcherId): ?WorkRecord
    {
        $title = self::text($hit['title'] ?? null);
        if ($title === null) {
            return null;
        }

        $source = is_array($hit['source'] ?? null) ? $hit['source'] : [];
        $identifiers = is_array($hit['identifiers'] ?? null) ? $hit['identifiers'] : [];

        // Read each author with the display name, and the ORCID iD the researcher's own entry cross-references
        $authors = [];
        $ids = ['wos:'.$researcherId];
        $names = is_array($hit['names'] ?? null) && is_array($hit['names']['authors'] ?? null) ? $hit['names']['authors'] : [];
        foreach ($names as $author) {
            $name = is_array($author) ? self::text($author['displayName'] ?? null) : null;
            if ($name !== null) {
                $authors[] = ['name' => $name, 'affiliation' => null];
            }

            $orcid = is_array($author) && ($author['researcherId'] ?? null) === $researcherId ? self::text($author['orcid'] ?? null) : null;
            if ($orcid !== null) {
                $ids[] = 'orcid:'.$orcid;
            }
        }

        $doi = self::text($identifiers['doi'] ?? null);
        $published = $source['publishYear'] ?? null;
        $year = is_int($published) || is_string($published) ? self::text((string) $published) : null;
        $pages = is_array($source['pages'] ?? null) ? self::text($source['pages']['range'] ?? null) : null;

        return new WorkRecord(
            $title,
            self::text($identifiers['pmid'] ?? null),
            $doi === null ? null : PublicationRepository::normalizeDoi($doi),
            self::text($source['sourceTitle'] ?? null),
            $year !== null && preg_match('/^\d{4}$/', $year) === 1 ? $year.'-01-01' : null,
            self::text($source['volume'] ?? null),
            self::text($source['issue'] ?? null),
            $pages,
            $authors,
            authorIdentifiers: array_values(array_unique($ids)),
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
