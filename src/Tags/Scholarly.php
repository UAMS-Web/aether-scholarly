<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Scholarly\Tags;

use Statamic\Entries\Entry as StoredEntry;
use Statamic\Facades\Entry;
use Statamic\Tags\Tags;
use UAMSWeb\Aether\Scholarly\Citations\CitationFormatter;
use UAMSWeb\Aether\Scholarly\Publications\PublicationRepository;
use UAMSWeb\Aether\Scholarly\Publications\VerificationStatus;

/**
 * The `{{ scholarly }}` tag: the add-on's frontend output.
 */
final class Scholarly extends Tags
{
    /**
     * The fields a template receives for each publication.
     *
     * @var list<string>
     */
    public const array FIELDS = ['title', 'journal', 'publication_date', 'authors', 'doi', 'pmid', 'external_urls'];

    /**
     * The sort used when the `sort` parameter is absent or names no field a template receives.
     */
    private const string DEFAULT_SORT = 'publication_date:desc';

    /**
     * The handle templates call the tag by.
     *
     * @var string
     */
    protected static $handle = 'scholarly';

    /**
     * `{{ scholarly:publications researcher="..." limit="10" sort="publication_date:desc" }}`
     *
     * Returns the approved publications linked to one researcher. A candidate or
     * rejected publication is never returned, and neither is any publication when
     * the researcher is unknown, so a typo cannot show another researcher's list.
     *
     * @return mixed The publications as a list Antlers loops over, or the `no_results` content when there are none.
     */
    public function publications(): mixed
    {
        // Resolve the researcher, and return nothing for one that does not exist
        $researcherId = $this->researcherId($this->params->get('researcher'));
        if ($researcherId === null) {
            return $this->parseNoResults();
        }

        // Sort, limit and reduce each approved publication to the fields a template receives
        $rows = array_map(self::row(...), $this->limit($this->sort(self::approved($researcherId))));

        return $rows === [] ? $this->parseNoResults() : $rows;
    }

    /**
     * `{{ scholarly:feed researcher="..." limit="10" sort="publication_date:desc" style="apa" }}`
     *
     * Returns the approved publications of one researcher as a JSON string, with the
     * fields `publications` returns plus `doi_url`, `formatted_authors` and `citation`
     * in the `style` (`ama`, `apa` or `vancouver`, default `apa`). A researcher who is
     * unknown or has none returns `[]`, and so does a style that is none of the three.
     * The JSON escapes `<`, `>` and `&`, so it is safe inside a script element.
     *
     * @return string The JSON array.
     */
    public function feed(): string
    {
        $researcherId = $this->researcherId($this->params->get('researcher'));
        $style = $this->params->get('style');
        $style = is_string($style) ? strtolower($style) : CitationFormatter::APA;
        if ($researcherId === null || ! in_array($style, CitationFormatter::STYLES, true)) {
            return '[]';
        }

        // Each row is what a template receives, with the three formatted values
        $formatter = new CitationFormatter;
        $rows = [];
        foreach ($this->limit($this->sort(self::approved($researcherId))) as $publication) {
            $authors = $publication->get('authors');
            $doi = $publication->get('doi');
            $rows[] = self::row($publication) + [
                'doi_url' => is_string($doi) && $doi !== '' ? 'https://doi.org/'.$doi : null,
                'formatted_authors' => $formatter->authors(is_array($authors) ? $authors : [], $style),
                'citation' => $formatter->format(CitationFormatter::dataOf($publication), $style),
            ];
        }

        return json_encode($rows, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_THROW_ON_ERROR);
    }

    /**
     * The approved publications linked to a researcher.
     *
     * @param  string  $researcherId  The researcher entry id.
     * @return list<StoredEntry> The publications that are approved, in storage order.
     */
    private static function approved(string $researcherId): array
    {
        $found = [];
        foreach (Entry::whereCollection(PublicationRepository::COLLECTION) as $publication) {
            if ($publication instanceof StoredEntry
                && $publication->get('verification_status') === VerificationStatus::Approved->value
                && in_array($researcherId, self::list($publication->get('researchers')), true)) {
                $found[] = $publication;
            }
        }

        return $found;
    }

    /**
     * Find the id of the researcher a parameter names.
     *
     * @param  mixed  $reference  The `researcher` parameter: an entry id or a slug.
     * @return ?string The id, or null when the parameter is empty or matches no entry.
     */
    private function researcherId(mixed $reference): ?string
    {
        // An absent parameter names nobody
        if (! is_string($reference) || trim($reference) === '') {
            return null;
        }

        // Look for an entry with the id, then for one with the slug, in the configured collections
        $reference = trim($reference);
        $found = Entry::find($reference);
        if ($found instanceof StoredEntry && in_array($found->collectionHandle(), self::collections(), true)) {
            return self::idOf($found);
        }

        foreach (self::collections() as $collection) {
            foreach (Entry::whereCollection($collection) as $candidate) {
                if ($candidate instanceof StoredEntry && $candidate->slug() === $reference) {
                    return self::idOf($candidate);
                }
            }
        }

        return null;
    }

    /**
     * Sort publications by the `sort` parameter, placing those without the field last.
     *
     * @param  list<StoredEntry>  $publications  The publications to sort.
     * @return list<StoredEntry> The sorted publications.
     */
    private function sort(array $publications): array
    {
        // Read the field and direction, falling back to the default for a field templates do not receive
        $parameter = $this->params->get('sort');
        [$field, $direction] = array_pad(explode(':', is_string($parameter) ? $parameter : self::DEFAULT_SORT, 2), 2, 'asc');
        if (! in_array($field, self::FIELDS, true) || ! in_array($direction, ['asc', 'desc'], true)) {
            [$field, $direction] = explode(':', self::DEFAULT_SORT);
        }

        // Split off the publications without a sortable value, so they follow the others either way
        $withValue = [];
        $without = [];
        foreach ($publications as $publication) {
            $value = $publication->get($field);
            if (is_string($value) && $value !== '') {
                $withValue[] = [$value, $publication];
            } else {
                $without[] = $publication;
            }
        }

        usort($withValue, static fn (array $a, array $b): int => strcmp($a[0], $b[0]) * ($direction === 'desc' ? -1 : 1));

        return [...array_column($withValue, 1), ...$without];
    }

    /**
     * Apply the `limit` parameter.
     *
     * @param  list<StoredEntry>  $publications  The sorted publications.
     * @return list<StoredEntry> The first `limit` publications, or all of them without a positive whole limit.
     */
    private function limit(array $publications): array
    {
        $limit = $this->params->get('limit');

        return is_numeric($limit) && (int) $limit > 0 ? array_slice($publications, 0, (int) $limit) : $publications;
    }

    /**
     * Reduce a publication to the fields a template receives.
     *
     * @param  StoredEntry  $publication  The publication.
     * @return array<string, mixed> The fields, each null when the publication has no value.
     */
    private static function row(StoredEntry $publication): array
    {
        $row = [];
        foreach (self::FIELDS as $field) {
            $row[$field] = $publication->get($field);
        }

        return $row;
    }

    /**
     * Read an entry's id.
     *
     * @param  StoredEntry  $entry  The entry.
     * @return ?string The id, or null when the entry has none.
     */
    private static function idOf(StoredEntry $entry): ?string
    {
        $id = $entry->id();

        return is_string($id) ? $id : null;
    }

    /**
     * Read a stored list as strings.
     *
     * @param  mixed  $value  The stored value.
     * @return list<string> The string items, or an empty list.
     */
    private static function list(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, is_string(...))) : [];
    }

    /**
     * The handles of the collections that hold researchers.
     *
     * @return list<string> The configured handles.
     */
    private static function collections(): array
    {
        $configured = config('aether-scholarly.researcher_collections', ['people']);

        return is_array($configured) ? array_values(array_filter($configured, is_string(...))) : [];
    }
}
