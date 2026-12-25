<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Scholarly\Import;

use InvalidArgumentException;
use UAMSWeb\Aether\Scholarly\Publications\PublicationWriter;

/**
 * Stores the works of a BibTeX or CSV file as candidates for one researcher.
 *
 * Nothing imported is scored or approved: every work waits in the review queue.
 * A work is merged into a stored publication when the DOI, then the PubMed id,
 * then a similar title matches. A malformed entry or row is reported with its
 * line and does not stop the rest.
 */
final readonly class PublicationImporter
{
    /**
     * The source handle recorded in `source_apis`.
     */
    public const string SOURCE = 'import';

    /**
     * @param  PublicationWriter  $writer  The writer that stores each work.
     * @param  BibtexParser  $bibtex  The BibTeX parser.
     * @param  CsvParser  $csv  The CSV parser.
     */
    public function __construct(private PublicationWriter $writer, private BibtexParser $bibtex, private CsvParser $csv) {}

    /**
     * Import a file's contents for a researcher.
     *
     * @param  string  $contents  The file's text.
     * @param  string  $format  `bibtex` or `csv`.
     * @param  string  $researcherId  The id of the researcher entry the works belong to.
     * @return array{created: int, updated: int, unchanged: int, problems: list<string>} The counts, and a description of each entry or row that could not be read.
     *
     * @throws InvalidArgumentException When the format is neither `bibtex` nor `csv`.
     */
    public function import(string $contents, string $format, string $researcherId): array
    {
        $read = match ($format) {
            'bibtex' => $this->bibtex->parse($contents),
            'csv' => $this->csv->parse($contents),
            default => throw new InvalidArgumentException("The format must be bibtex or csv, got {$format}."),
        };

        // Store each work as a candidate with no score, matching by title as well as identifier
        $counts = [PublicationWriter::CREATED => 0, PublicationWriter::UPDATED => 0, PublicationWriter::UNCHANGED => 0];
        foreach ($read->works as $work) {
            $counts[$this->writer->store($work, self::SOURCE, $researcherId, null, true)]++;
        }

        return [
            'created' => $counts[PublicationWriter::CREATED],
            'updated' => $counts[PublicationWriter::UPDATED],
            'unchanged' => $counts[PublicationWriter::UNCHANGED],
            'problems' => $read->problems,
        ];
    }
}
