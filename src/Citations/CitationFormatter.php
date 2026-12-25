<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Scholarly\Citations;

use InvalidArgumentException;
use Statamic\Entries\Entry as StoredEntry;

/**
 * Formats a publication as a citation in AMA, APA or Vancouver style.
 *
 * The input is a publication's stored data: `title`, `authors` (a list of
 * `name`/`affiliation` maps with the given name first), `journal`,
 * `publication_date`, `volume`, `issue`, `pages` and `doi`. A part the publication
 * lacks is left out. Journal names are printed as stored, never abbreviated.
 */
final class CitationFormatter
{
    public const string AMA = 'ama';

    public const string APA = 'apa';

    public const string VANCOUVER = 'vancouver';

    /**
     * The styles this class formats.
     *
     * @var list<string>
     */
    public const array STYLES = [self::AMA, self::APA, self::VANCOUVER];

    /**
     * Format a publication.
     *
     * @param  array<mixed>  $publication  The publication's data.
     * @param  string  $style  One of the `STYLES`, in any case.
     * @return string The citation.
     *
     * @throws InvalidArgumentException When the style is not one of the `STYLES`.
     */
    public function format(array $publication, string $style): string
    {
        $style = strtolower($style);
        $parts = [
            'title' => self::text($publication['title'] ?? null),
            'journal' => self::text($publication['journal'] ?? null),
            'year' => self::year($publication['publication_date'] ?? null),
            'volume' => self::text($publication['volume'] ?? null),
            'issue' => self::text($publication['issue'] ?? null),
            'pages' => self::text($publication['pages'] ?? null),
            'doi' => self::text($publication['doi'] ?? null),
        ];
        $names = self::names($publication['authors'] ?? null);

        return match ($style) {
            self::AMA => $this->ama($names, $parts),
            self::APA => $this->apa($names, $parts),
            self::VANCOUVER => $this->vancouver($names, $parts),
            default => throw new InvalidArgumentException("The citation style must be ama, apa or vancouver, got {$style}."),
        };
    }

    /**
     * The data of a stored publication that a citation reads.
     *
     * @param  StoredEntry  $publication  The publication.
     * @return array<string, mixed> The cited fields, each null when the publication has no value.
     */
    public static function dataOf(StoredEntry $publication): array
    {
        $data = [];
        foreach (['title', 'authors', 'journal', 'publication_date', 'volume', 'issue', 'pages', 'doi'] as $field) {
            $data[$field] = $publication->get($field);
        }

        return $data;
    }

    /**
     * The author list of a style, as a citation prints it.
     *
     * @param  array<mixed>  $authors  The publication's `authors` value.
     * @param  string  $style  One of the `STYLES`.
     * @return string The authors, or an empty string when there are none.
     *
     * @throws InvalidArgumentException When the style is not one of the `STYLES`.
     */
    public function authors(array $authors, string $style): string
    {
        $names = self::names($authors);

        return match (strtolower($style)) {
            self::AMA => $this->listAma($names),
            self::APA => $this->listApa($names),
            self::VANCOUVER => $this->listVancouver($names),
            default => throw new InvalidArgumentException("The citation style must be ama, apa or vancouver, got {$style}."),
        };
    }

    /**
     * AMA: `McCoy LM, Chapel C. Title. Journal. 2020;12(3):201-209. doi:10.1000/x`.
     *
     * @param  list<array{string, list<string>}>  $names  The authors as surname and initials.
     * @param  array<string, ?string>  $parts  The publication's parts.
     * @return string The citation.
     */
    private function ama(array $names, array $parts): string
    {
        $locator = self::locator($parts, $parts['pages']);

        return self::join([
            self::sentence($this->listAma($names)),
            self::sentence($parts['title']),
            self::sentence($parts['journal']),
            self::sentence($locator),
            $parts['doi'] === null ? null : 'doi:'.$parts['doi'],
        ]);
    }

    /**
     * Vancouver: as AMA, with up to six authors, an abbreviated last page and `doi: `.
     *
     * @param  list<array{string, list<string>}>  $names  The authors as surname and initials.
     * @param  array<string, ?string>  $parts  The publication's parts.
     * @return string The citation.
     */
    private function vancouver(array $names, array $parts): string
    {
        $locator = self::locator($parts, self::abbreviatedPages($parts['pages']));

        return self::join([
            self::sentence($this->listVancouver($names)),
            self::sentence($parts['title']),
            self::sentence($parts['journal']),
            self::sentence($locator),
            $parts['doi'] === null ? null : 'doi: '.$parts['doi'],
        ]);
    }

    /**
     * APA 7: `McCoy, L. M., & Chapel, C. (2020). Title. Journal, 12(3), 201-209. https://doi.org/10.1000/x`.
     *
     * @param  list<array{string, list<string>}>  $names  The authors as surname and initials.
     * @param  array<string, ?string>  $parts  The publication's parts.
     * @return string The citation.
     */
    private function apa(array $names, array $parts): string
    {
        // The source part reads `Journal, 12(3), 201-209`
        $source = $parts['journal'];
        if ($source !== null && $parts['volume'] !== null) {
            $source .= ', '.$parts['volume'].($parts['issue'] === null ? '' : '('.$parts['issue'].')');
        }

        if ($source !== null && $parts['pages'] !== null) {
            $source .= ', '.$parts['pages'];
        }

        $authors = $this->listApa($names);

        return self::join([
            $authors === '' ? null : self::sentence($authors),
            '('.($parts['year'] ?? 'n.d.').').',
            self::sentence($parts['title']),
            self::sentence($source),
            $parts['doi'] === null ? null : 'https://doi.org/'.$parts['doi'],
        ]);
    }

    /**
     * AMA authors: all up to six, otherwise the first three and `et al`.
     *
     * @param  list<array{string, list<string>}>  $names  The authors as surname and initials.
     * @return string The list.
     */
    private function listAma(array $names): string
    {
        $shown = count($names) > 6 ? array_slice($names, 0, 3) : $names;

        return implode(', ', array_map(self::surnameInitials(...), $shown)).(count($names) > 6 ? ', et al' : '');
    }

    /**
     * Vancouver authors: all up to six, otherwise the first six and `et al`.
     *
     * @param  list<array{string, list<string>}>  $names  The authors as surname and initials.
     * @return string The list.
     */
    private function listVancouver(array $names): string
    {
        return implode(', ', array_map(self::surnameInitials(...), array_slice($names, 0, 6))).(count($names) > 6 ? ', et al' : '');
    }

    /**
     * APA authors: `Surname, I. I.` joined with `&` before the last, the first 19 then `. . .` and the last above 20.
     *
     * @param  list<array{string, list<string>}>  $names  The authors as surname and initials.
     * @return string The list.
     */
    private function listApa(array $names): string
    {
        $forms = array_map(static fn (array $name): string => $name[1] === [] ? $name[0] : $name[0].', '.implode(' ', array_map(static fn (string $initial): string => $initial.'.', $name[1])), $names);
        $count = count($forms);
        if ($count <= 1) {
            return $forms[0] ?? '';
        }

        if ($count === 2) {
            return $forms[0].', & '.$forms[1];
        }

        if ($count > 20) {
            return implode(', ', array_slice($forms, 0, 19)).', . . . '.$forms[$count - 1];
        }

        return implode(', ', array_slice($forms, 0, -1)).', & '.$forms[$count - 1];
    }

    /**
     * Read the authors as surname and initials.
     *
     * @param  mixed  $authors  The stored `authors` value.
     * @return list<array{string, list<string>}> Each author's surname and given-name initials.
     */
    private static function names(mixed $authors): array
    {
        $names = [];
        foreach (is_array($authors) ? $authors : [] as $author) {
            $name = is_array($author) ? ($author['name'] ?? null) : $author;
            $name = self::text($name);
            if ($name === null) {
                continue;
            }

            // The last word is the surname, and the words before it are given names
            $words = explode(' ', $name);
            $surname = array_pop($words);
            $initials = [];
            foreach ($words as $word) {
                foreach (explode('-', $word) as $piece) {
                    if ($piece !== '') {
                        $initials[] = mb_strtoupper(mb_substr($piece, 0, 1));
                    }
                }
            }

            $names[] = [$surname, $initials];
        }

        return $names;
    }

    /**
     * `McCoy LM`.
     *
     * @param  array{string, list<string>}  $name  The surname and initials.
     * @return string The name.
     */
    private static function surnameInitials(array $name): string
    {
        return $name[0].($name[1] === [] ? '' : ' '.implode('', $name[1]));
    }

    /**
     * `2020;12(3):201-209`, or the parts that exist.
     *
     * @param  array<string, ?string>  $parts  The publication's parts.
     * @param  ?string  $pages  The pages as the style prints them.
     * @return ?string The locator, or null when there is none.
     */
    private static function locator(array $parts, ?string $pages): ?string
    {
        $locator = $parts['year'] ?? '';
        if ($parts['volume'] !== null) {
            $locator .= ($locator === '' ? '' : ';').$parts['volume'].($parts['issue'] === null ? '' : '('.$parts['issue'].')');
        }

        if ($pages !== null) {
            $locator .= ($locator === '' ? '' : ':').$pages;
        }

        return $locator === '' ? null : $locator;
    }

    /**
     * Shorten the last page of a range: `201-209` becomes `201-9`.
     *
     * @param  ?string  $pages  The pages as stored.
     * @return ?string The pages with the repeated leading digits of the last page dropped.
     */
    private static function abbreviatedPages(?string $pages): ?string
    {
        if ($pages === null || preg_match('/^(\d+)\s*[-\x{2013}]+\s*(\d+)$/u', $pages, $match) !== 1 || strlen($match[2]) < strlen($match[1])) {
            return $pages === null ? null : (string) preg_replace('/\s*[\x{2013}]\s*/u', '-', $pages);
        }

        $shared = 0;
        while ($shared < strlen($match[1]) - 1 && $match[1][$shared] === $match[2][$shared]) {
            $shared++;
        }

        return $match[1].'-'.substr($match[2], $shared);
    }

    /**
     * End a part with a full stop, unless it ends a sentence already.
     *
     * @param  ?string  $text  The part.
     * @return ?string The part, or null when it is empty.
     */
    private static function sentence(?string $text): ?string
    {
        if ($text === null || $text === '') {
            return null;
        }

        return preg_match('/[.?!]$/', $text) === 1 ? $text : $text.'.';
    }

    /**
     * Join the parts that exist with a space.
     *
     * @param  list<?string>  $parts  The parts.
     * @return string The citation.
     */
    private static function join(array $parts): string
    {
        return implode(' ', array_filter($parts, static fn (?string $part): bool => $part !== null && $part !== ''));
    }

    /**
     * A stored value as trimmed text.
     *
     * @param  mixed  $value  The value.
     * @return ?string The text, or null when it is empty or not text.
     */
    private static function text(mixed $value): ?string
    {
        if (is_int($value) || is_float($value)) {
            $value = (string) $value;
        }

        $value = is_string($value) ? trim((string) preg_replace('/\s+/', ' ', $value)) : '';

        return $value === '' ? null : $value;
    }

    /**
     * The year of a stored date.
     *
     * @param  mixed  $date  The stored `publication_date`.
     * @return ?string The four-digit year, or null when there is none.
     */
    private static function year(mixed $date): ?string
    {
        return is_string($date) && preg_match('/^\d{4}/', $date, $match) === 1 ? $match[0] : null;
    }
}
