<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Scholarly\Sources;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use SimpleXMLElement;
use UAMSWeb\Aether\Scholarly\Publications\PublicationRepository;
use UAMSWeb\Aether\Scholarly\Publications\WorkRecord;

/**
 * Searches PubMed by author string through the NCBI E-utilities.
 *
 * A name search returns every author who shares the string, so its results are
 * candidates only. Requests are spaced to stay inside the rate limit for the
 * key state: 3 a second without an API key, 10 with one.
 */
final class PubmedClient
{
    /**
     * The base URL of the E-utilities.
     */
    public const string BASE_URL = 'https://eutils.ncbi.nlm.nih.gov/entrez/eutils';

    /**
     * The most records one search returns.
     */
    public const int MAX_RESULTS = 200;

    /**
     * The month abbreviations PubMed prints, by number.
     *
     * @var list<string>
     */
    private const array MONTHS = ['jan', 'feb', 'mar', 'apr', 'may', 'jun', 'jul', 'aug', 'sep', 'oct', 'nov', 'dec'];

    /**
     * When the last request was sent, in seconds since the epoch.
     */
    private float $lastRequestAt = 0.0;

    /**
     * Whether the client sends an API key.
     *
     * @return bool True when a key is configured.
     */
    public function hasApiKey(): bool
    {
        return $this->apiKey() !== null;
    }

    /**
     * Read the configured API key at the moment it is needed, so a change to the setting applies without rebuilding the client.
     *
     * @return ?string The key, or null when none is configured.
     */
    private function apiKey(): ?string
    {
        $key = config('aether-scholarly.pubmed_api_key');

        return is_string($key) && $key !== '' ? $key : null;
    }

    /**
     * The shortest time between two requests, in seconds.
     *
     * @return float 0.1 with an API key, which allows 10 requests a second, otherwise 0.34 for the 3 a second the unauthenticated limit allows.
     */
    public function interval(): float
    {
        return $this->hasApiKey() ? 0.1 : 0.34;
    }

    /**
     * Search PubMed for an author string and read the matching records.
     *
     * @param  string  $authorString  The author as PubMed indexes the name, for example `mccoy lm`.
     * @return array{works: list<WorkRecord>, problems: list<string>} The records, and a description of each article that could not be read.
     *
     * @throws SourceException When PubMed cannot be reached, answers with an error, or returns a response the add-on cannot read.
     */
    public function search(string $authorString): array
    {
        // Find the PubMed ids the author string matches
        $search = $this->get('esearch.fcgi', [
            'db' => 'pubmed',
            'term' => trim($authorString).'[Author]',
            'retmax' => self::MAX_RESULTS,
            'retmode' => 'json',
        ]);
        $ids = $search->json('esearchresult.idlist');
        if (! is_array($ids)) {
            throw new SourceException('PubMed returned a search response without an id list.');
        }

        // A search with no matches has nothing to fetch
        $ids = array_values(array_filter($ids, is_string(...)));
        if ($ids === []) {
            return ['works' => [], 'problems' => []];
        }

        // Fetch the records for the ids as XML
        $fetch = $this->get('efetch.fcgi', ['db' => 'pubmed', 'id' => implode(',', $ids), 'retmode' => 'xml']);

        return $this->parse($fetch->body());
    }

    /**
     * Send one throttled request to the E-utilities.
     *
     * @param  string  $endpoint  The endpoint file, for example `esearch.fcgi`.
     * @param  array<string, string|int>  $query  The query parameters, without the key and tool name.
     * @return Response The successful response.
     *
     * @throws SourceException When the request fails or the response is an error.
     */
    private function get(string $endpoint, array $query): Response
    {
        // Wait out the remainder of the interval since the last request
        $wait = $this->lastRequestAt + $this->interval() - microtime(true);
        if ($wait > 0) {
            Sleep::usleep((int) ceil($wait * 1_000_000));
        }

        // Send the request, turning a network failure into a source failure
        $this->lastRequestAt = microtime(true);
        $query['tool'] = 'aether-scholarly';
        $key = $this->apiKey();
        if ($key !== null) {
            $query['api_key'] = $key;
        }

        try {
            $response = Http::timeout(30)->get(self::BASE_URL.'/'.$endpoint, $query);
        } catch (ConnectionException $connectionException) {
            throw new SourceException('PubMed could not be reached: '.$connectionException->getMessage(), 0, $connectionException);
        }

        // Refuse an error response, which includes a rate limit
        if ($response->failed()) {
            throw new SourceException(sprintf('PubMed answered HTTP %d.', $response->status()));
        }

        return $response;
    }

    /**
     * Read the articles of an efetch response.
     *
     * @param  string  $xml  The response body.
     * @return array{works: list<WorkRecord>, problems: list<string>} The records and the problems.
     *
     * @throws SourceException When the body is not a PubMed article set.
     */
    private function parse(string $xml): array
    {
        // Parse without network access, collecting parse errors instead of emitting warnings
        $previous = libxml_use_internal_errors(true);
        $document = simplexml_load_string($xml, SimpleXMLElement::class, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if ($document === false || $document->getName() !== 'PubmedArticleSet') {
            throw new SourceException('PubMed returned a response that is not a PubMed article set.');
        }

        // Read each article, describing the ones without a PubMed id or a title
        $works = [];
        $problems = [];
        foreach ($document->PubmedArticle as $article) {
            $pmid = self::text($article->MedlineCitation->PMID);
            $title = self::text($article->MedlineCitation->Article->ArticleTitle);
            if ($pmid === null || $title === null) {
                $problems[] = $pmid === null ? 'an article has no PubMed id' : "PMID {$pmid} has no title";

                continue;
            }

            $works[] = $this->record($article, $pmid, $title);
        }

        return ['works' => $works, 'problems' => $problems];
    }

    /**
     * Build a record from one article.
     *
     * @param  SimpleXMLElement  $article  The `PubmedArticle` element.
     * @param  string  $pmid  The article's PubMed id.
     * @param  string  $title  The article's title.
     * @return WorkRecord The record.
     */
    private function record(SimpleXMLElement $article, string $pmid, string $title): WorkRecord
    {
        $citation = $article->MedlineCitation->Article;

        // Read the DOI from the article's identifier list
        $doi = null;
        foreach ($article->PubmedData->ArticleIdList->ArticleId ?? [] as $identifier) {
            if ((string) $identifier['IdType'] === 'doi' && self::text($identifier) !== null) {
                $doi = PublicationRepository::normalizeDoi((string) $identifier);

                break;
            }
        }

        // Read each author with the first affiliation, or the collective name of a group
        $authors = [];
        foreach ($citation->AuthorList->Author ?? [] as $author) {
            $name = self::text($author->CollectiveName) ?? trim(($author->ForeName).' '.($author->LastName));
            if ($name !== '') {
                $authors[] = ['name' => $name, 'affiliation' => self::text($author->AffiliationInfo->Affiliation)];
            }
        }

        // Read the MeSH descriptors the article is indexed with
        $mesh = [];
        foreach ($article->MedlineCitation->MeshHeadingList->MeshHeading ?? [] as $heading) {
            $descriptor = self::text($heading->DescriptorName);
            if ($descriptor !== null) {
                $mesh[] = $descriptor;
            }
        }

        return new WorkRecord(
            $title,
            $pmid,
            $doi,
            self::text($citation->Journal->Title),
            self::date($citation->Journal->JournalIssue->PubDate),
            self::text($citation->Journal->JournalIssue->Volume),
            self::text($citation->Journal->JournalIssue->Issue),
            self::text($citation->Pagination->MedlinePgn),
            $authors,
            $mesh,
        );
    }

    /**
     * Read a `PubDate` element as `YYYY-MM-DD`, filling a missing month or day with the first.
     *
     * @param  SimpleXMLElement  $date  The `PubDate` element.
     * @return ?string The date, or null when it has no year.
     */
    private static function date(SimpleXMLElement $date): ?string
    {
        // A year is the minimum; a `MedlineDate` such as `2019 Jun-Jul` carries it as its first word
        $year = self::text($date->Year) ?? (preg_match('/^\d{4}/', (string) $date->MedlineDate, $match) === 1 ? $match[0] : null);
        if ($year === null) {
            return null;
        }

        // PubMed prints the month as digits or as an abbreviation
        $monthText = strtolower(substr((string) $date->Month, 0, 3));
        $index = array_search($monthText, self::MONTHS, true);
        $number = preg_match('/^\d+$/', $monthText) === 1 ? (int) $monthText : (is_int($index) ? $index + 1 : 1);
        $day = preg_match('/^\d+$/', (string) $date->Day) === 1 ? (int) $date->Day : 1;

        return sprintf('%s-%02d-%02d', $year, min(max($number, 1), 12), min(max($day, 1), 31));
    }

    /**
     * Read an element's text.
     *
     * @param  ?SimpleXMLElement  $element  The element, which may be absent.
     * @return ?string The trimmed text, or null when the element is absent or empty.
     */
    private static function text(?SimpleXMLElement $element): ?string
    {
        $text = $element instanceof SimpleXMLElement ? trim((string) $element) : '';

        return $text === '' ? null : $text;
    }
}
