<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Scholarly\Import;

use UAMSWeb\Aether\Scholarly\Publications\WorkRecord;

/**
 * Reads a CSV export with a header row.
 *
 * Columns are matched by name, ignoring case: `title` is required, and `authors`,
 * `year` (or `date`), `journal`, `doi`, `pmid`, `volume`, `issue` and `pages` are
 * read when present. A row is one line: a quoted field that spans lines is not read.
 */
final class CsvParser
{
    /**
     * Read the contents of a CSV file.
     *
     * @param  string  $contents  The file's text.
     * @return ImportResult The works and the problems.
     */
    public function parse(string $contents): ImportResult
    {
        $lines = preg_split('/\R/', (string) preg_replace('/^\xEF\xBB\xBF/', '', $contents)) ?: [];

        // Find the header, which is the first non-empty line
        $header = null;
        $works = [];
        $problems = [];
        foreach ($lines as $index => $line) {
            $number = $index + 1;
            if (trim($line) === '') {
                continue;
            }

            $cells = str_getcsv($line, ',', '"', '');
            if ($header === null) {
                $header = array_map(static fn (?string $cell): string => strtolower(trim((string) $cell)), $cells);
                if (! in_array('title', $header, true)) {
                    return new ImportResult([], ["line {$number}: the header row has no title column"]);
                }

                continue;
            }

            // A row with more cells than the header, or fewer, cannot be matched to columns
            if (count($cells) !== count($header)) {
                $problems[] = sprintf('line %d: expected %d columns, found %d', $number, count($header), count($cells));

                continue;
            }

            $row = array_combine($header, array_map(static fn (?string $cell): string => (string) $cell, $cells));
            $title = Names::text($row['title']);
            if ($title === null) {
                $problems[] = "line {$number}: no title";

                continue;
            }

            $works[] = new WorkRecord(
                $title,
                Names::text($row['pmid'] ?? null),
                Names::doi($row['doi'] ?? ''),
                Names::text($row['journal'] ?? null),
                Names::date($row['year'] ?? $row['date'] ?? ''),
                Names::text($row['volume'] ?? null),
                Names::text($row['issue'] ?? null),
                Names::text($row['pages'] ?? null),
                Names::authors($row['authors'] ?? ''),
            );
        }

        return new ImportResult($works, $problems);
    }
}
