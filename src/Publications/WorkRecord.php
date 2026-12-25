<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Scholarly\Publications;

/**
 * One publication as a source reported it, before it is stored.
 */
final readonly class WorkRecord
{
    /**
     * @param  string  $title  The work's title.
     * @param  ?string  $pmid  The PubMed id, or null when the source reports none.
     * @param  ?string  $doi  The DOI in its normalized form, or null when the source reports none.
     * @param  ?string  $journal  The journal title, or null when the source reports none.
     * @param  ?string  $publicationDate  The date as `YYYY-MM-DD`, or null when the source reports no year.
     * @param  ?string  $volume  The journal volume, or null when the source reports none.
     * @param  ?string  $issue  The journal issue, or null when the source reports none.
     * @param  ?string  $pages  The page range, or null when the source reports none.
     * @param  list<array{name: string, affiliation: ?string}>  $authors  The authors in order, each with the affiliation the source gives, or none when the source lists no authors.
     * @param  list<string>  $meshTerms  The MeSH descriptors the source assigns, or none when it assigns none.
     * @param  list<string>  $authorIdentifiers  The researcher's identifiers the source reports for the work, each as `scheme:value` such as `scopus:123` or `orcid:0000-0002-1825-0097`.
     */
    public function __construct(
        public string $title,
        public ?string $pmid,
        public ?string $doi,
        public ?string $journal,
        public ?string $publicationDate,
        public ?string $volume = null,
        public ?string $issue = null,
        public ?string $pages = null,
        public array $authors = [],
        public array $meshTerms = [],
        public array $authorIdentifiers = [],
    ) {}

    /**
     * Whether the record carries an identifier the add-on can deduplicate on.
     *
     * @return bool True when it has a PubMed id or a DOI.
     */
    public function isIdentifiable(): bool
    {
        return $this->pmid !== null || $this->doi !== null;
    }
}
