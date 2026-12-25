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
     */
    public function __construct(
        public string $title,
        public ?string $pmid,
        public ?string $doi,
        public ?string $journal,
        public ?string $publicationDate,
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
