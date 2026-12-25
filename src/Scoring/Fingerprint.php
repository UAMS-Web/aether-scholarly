<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Scholarly\Scoring;

use UAMSWeb\Aether\Scholarly\Publications\WorkRecord;

/**
 * What a researcher's confirmed works have in common: co-authors, MeSH terms,
 * journals, affiliations and years.
 */
final readonly class Fingerprint
{
    /**
     * @param  array<string, true>  $coauthors  The co-author keys, see `authorKey()`.
     * @param  array<string, true>  $mesh  The lowercased MeSH terms.
     * @param  array<string, true>  $journals  The lowercased journal titles.
     * @param  array<string, true>  $affiliations  The lowercased affiliations of the researcher's own byline.
     * @param  list<int>  $years  The publication years.
     */
    public function __construct(
        public array $coauthors = [],
        public array $mesh = [],
        public array $journals = [],
        public array $affiliations = [],
        public array $years = [],
    ) {}

    /**
     * Build a fingerprint from works.
     *
     * @param  list<WorkRecord>  $works  The works to learn from.
     * @param  string  $surname  The researcher's lowercased surname, used to tell the researcher from the co-authors.
     * @return self The fingerprint.
     */
    public static function fromWorks(array $works, string $surname): self
    {
        $coauthors = [];
        $mesh = [];
        $journals = [];
        $affiliations = [];
        $years = [];
        foreach ($works as $work) {
            foreach ($work->authors as $author) {
                // The researcher's own byline gives affiliations, the others give co-authors
                if (self::isSurname($author['name'], $surname)) {
                    $affiliation = self::clean($author['affiliation'] ?? '');
                    if ($affiliation !== '') {
                        $affiliations[$affiliation] = true;
                    }
                } else {
                    $coauthors[self::authorKey($author['name'])] = true;
                }
            }

            foreach ($work->meshTerms as $term) {
                $mesh[self::clean($term)] = true;
            }

            $journal = self::clean($work->journal ?? '');
            if ($journal !== '') {
                $journals[$journal] = true;
            }

            if ($work->publicationDate !== null) {
                $years[] = (int) substr($work->publicationDate, 0, 4);
            }
        }

        return new self($coauthors, $mesh, $journals, $affiliations, $years);
    }

    /**
     * Whether the fingerprint holds nothing to compare with.
     *
     * @return bool True when no work contributed a co-author, term, journal, affiliation or year.
     */
    public function isEmpty(): bool
    {
        return $this->coauthors === [] && $this->mesh === [] && $this->journals === [] && $this->affiliations === [] && $this->years === [];
    }

    /**
     * Whether an author name carries a surname.
     *
     * @param  string  $name  The author's name, given name first.
     * @param  string  $surname  The lowercased surname.
     * @return bool True when the name's last word is the surname.
     */
    public static function isSurname(string $name, string $surname): bool
    {
        return $surname !== '' && self::lastWord($name) === $surname;
    }

    /**
     * The key two spellings of one author share: the surname and the first initial.
     *
     * @param  string  $name  The author's name, given name first.
     * @return string The key, for example `smith j`.
     */
    public static function authorKey(string $name): string
    {
        $words = explode(' ', self::clean($name));

        return self::lastWord($name).' '.substr($words[0], 0, 1);
    }

    /**
     * Normalize text for comparison.
     *
     * @param  string  $text  The text.
     * @return string The text lowercased, without punctuation, with single spaces.
     */
    public static function clean(string $text): string
    {
        return trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($text))));
    }

    /**
     * The last word of a name.
     *
     * @param  string  $name  The name.
     * @return string The last word, normalized.
     */
    private static function lastWord(string $name): string
    {
        $words = explode(' ', self::clean($name));

        return $words[count($words) - 1];
    }
}
