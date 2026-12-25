<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Scholarly\Import;

/**
 * Reads author lists as the exports write them.
 */
final class Names
{
    /**
     * Split an author list into authors with the given name first.
     *
     * @param  string  $list  Authors joined by ` and ` or `;`, each as `Last, First` or `First Last`.
     * @return list<array{name: string, affiliation: ?string}> The authors in order.
     */
    public static function authors(string $list): array
    {
        $authors = [];
        foreach (preg_split('/\s+and\s+|\s*;\s*/i', $list) ?: [] as $name) {
            $name = trim($name);
            if ($name === '') {
                continue;
            }

            // Turn `Last, First` into `First Last`
            if (str_contains($name, ',')) {
                [$last, $first] = array_map(trim(...), explode(',', $name, 2));
                $name = trim($first.' '.$last);
            }

            $authors[] = ['name' => $name, 'affiliation' => null];
        }

        return $authors;
    }

    /**
     * Build a date from a year.
     *
     * @param  string  $year  The text of a year column or field.
     * @return ?string The year as `YYYY-01-01`, or null when the text holds no four-digit year.
     */
    public static function date(string $year): ?string
    {
        return preg_match('/\b(\d{4})\b/', $year, $match) === 1 ? $match[1].'-01-01' : null;
    }

    /**
     * Normalize a DOI, dropping a resolver prefix.
     *
     * @param  string  $doi  The DOI as the file wrote it.
     * @return ?string The bare, lower-cased DOI, or null when empty.
     */
    public static function doi(string $doi): ?string
    {
        $doi = strtolower(trim((string) preg_replace('#^https?://(dx\.)?doi\.org/#i', '', trim($doi))));

        return $doi === '' ? null : $doi;
    }

    /**
     * A non-empty trimmed string, or null.
     *
     * @param  ?string  $text  The text.
     * @return ?string The trimmed text, or null when empty.
     */
    public static function text(?string $text): ?string
    {
        $text = trim((string) preg_replace('/\s+/', ' ', (string) $text));

        return $text === '' ? null : $text;
    }
}
