<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Scholarly\Import;

use UAMSWeb\Aether\Scholarly\Publications\WorkRecord;

/**
 * Reads the entries of a BibTeX file.
 *
 * Entries are read from `@type{key, field = {value}, ...}`, with values in braces,
 * in quotes or bare. `@comment`, `@string` and `@preamble` are skipped. An entry
 * whose braces do not close is reported with its line and the scan resumes at the
 * next `@`.
 */
final class BibtexParser
{
    /**
     * The entry types that carry no publication.
     */
    private const array SKIPPED = ['comment', 'string', 'preamble'];

    /**
     * Read the contents of a BibTeX file.
     *
     * @param  string  $contents  The file's text.
     * @return ImportResult The works and the problems.
     */
    public function parse(string $contents): ImportResult
    {
        $works = [];
        $problems = [];
        $offset = 0;
        while (preg_match('/@(\w+)\s*\{/', $contents, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $start = (int) $match[0][1];
            $bodyStart = $start + strlen($match[0][0]);
            $line = substr_count($contents, "\n", 0, $start) + 1;
            $end = $this->closing($contents, $bodyStart);

            // An entry that never closes is reported, and the scan resumes after its opening
            if ($end === null) {
                $problems[] = "line {$line}: the entry is not closed";
                $offset = $bodyStart;

                continue;
            }

            $offset = $end + 1;
            if (in_array(strtolower($match[1][0]), self::SKIPPED, true)) {
                continue;
            }

            $fields = $this->fields(substr($contents, $bodyStart, $end - $bodyStart));
            $title = Names::text($fields['title'] ?? null);
            if ($title === null) {
                $problems[] = "line {$line}: no title";

                continue;
            }

            $works[] = new WorkRecord(
                $title,
                Names::text($fields['pmid'] ?? null),
                Names::doi($fields['doi'] ?? ''),
                Names::text($fields['journal'] ?? $fields['journaltitle'] ?? null),
                Names::date($fields['year'] ?? $fields['date'] ?? ''),
                Names::text($fields['volume'] ?? null),
                Names::text($fields['number'] ?? $fields['issue'] ?? null),
                Names::text($fields['pages'] ?? null),
                Names::authors($fields['author'] ?? ''),
            );
        }

        return new ImportResult($works, $problems);
    }

    /**
     * Find the brace that closes an entry.
     *
     * @param  string  $text  The file's text.
     * @param  int  $from  The offset just after the opening brace.
     * @return ?int The offset of the closing brace, or null when the braces never balance.
     */
    private function closing(string $text, int $from): ?int
    {
        $depth = 1;
        $length = strlen($text);
        for ($i = $from; $i < $length; $i++) {
            if ($text[$i] === '{') {
                $depth++;
            } elseif ($text[$i] === '}' && --$depth === 0) {
                return $i;
            }
        }

        return null;
    }

    /**
     * Read the `name = value` fields of an entry body.
     *
     * @param  string  $body  The text between the entry's braces, starting with its key.
     * @return array<string, string> The field values by lowercased name, with braces and line breaks removed.
     */
    private function fields(string $body): array
    {
        $fields = [];
        $offset = (int) strpos($body.',', ',');
        while (preg_match('/\s*,?\s*([\w-]+)\s*=\s*/', $body, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $valueStart = (int) $match[0][1] + strlen($match[0][0]);
            $name = strtolower($match[1][0]);
            [$value, $offset] = $this->value($body, $valueStart);
            $fields[$name] = (string) preg_replace('/\s+/', ' ', str_replace(['{', '}'], '', $value));
        }

        return $fields;
    }

    /**
     * Read one field value.
     *
     * @param  string  $body  The entry body.
     * @param  int  $from  The offset where the value starts.
     * @return array{0: string, 1: int} The value and the offset after it.
     */
    private function value(string $body, int $from): array
    {
        $length = strlen($body);
        $first = $body[$from] ?? '';

        // A braced value runs to its balancing brace
        if ($first === '{') {
            $depth = 0;
            for ($i = $from; $i < $length; $i++) {
                $depth += $body[$i] === '{' ? 1 : ($body[$i] === '}' ? -1 : 0);
                if ($depth === 0) {
                    return [substr($body, $from + 1, $i - $from - 1), $i + 1];
                }
            }

            return [substr($body, $from + 1), $length];
        }

        // A quoted value runs to the next quote
        if ($first === '"') {
            $close = strpos($body, '"', $from + 1);

            return $close === false ? [substr($body, $from + 1), $length] : [substr($body, $from + 1, $close - $from - 1), $close + 1];
        }

        // A bare value, such as a year, runs to the next comma
        $comma = strpos($body, ',', $from);

        return $comma === false ? [trim(substr($body, $from)), $length] : [trim(substr($body, $from, $comma - $from)), $comma];
    }
}
