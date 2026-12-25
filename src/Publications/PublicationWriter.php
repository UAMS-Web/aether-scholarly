<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Scholarly\Publications;

use Illuminate\Support\Str;
use Statamic\Entries\Entry as StoredEntry;

/**
 * Stores a fetched work as a candidate publication, or adds a source and a
 * researcher to the publication already stored for it.
 */
final readonly class PublicationWriter
{
    public const string CREATED = 'created';

    public const string UPDATED = 'updated';

    public const string UNCHANGED = 'unchanged';

    /**
     * @param  PublicationRepository  $repository  The lookup that decides whether a work is already stored.
     */
    public function __construct(private PublicationRepository $repository) {}

    /**
     * Store a work for a researcher.
     *
     * @param  WorkRecord  $work  The work as the source reported it.
     * @param  string  $source  The source handle, for example `orcid`.
     * @param  string  $researcherId  The id of the researcher entry the work belongs to.
     * @return string One of the `CREATED`, `UPDATED` and `UNCHANGED` constants.
     */
    public function store(WorkRecord $work, string $source, string $researcherId): string
    {
        // Add the source and the researcher to a publication that is already stored
        $existing = $this->repository->find($work->pmid, $work->doi);
        if ($existing instanceof StoredEntry) {
            return $this->merge($existing, $source, $researcherId);
        }

        // Otherwise create a candidate, with the id as part of the slug so two titles never share a file
        $id = Str::uuid()->toString();
        $entry = new StoredEntry;
        $entry->collection(PublicationRepository::COLLECTION);
        $entry->id($id);
        $entry->slug((Str::slug(Str::limit($work->title, 80, '')) ?: 'publication').'-'.substr($id, 0, 8));
        $entry->data(array_filter([
            'title' => $work->title,
            'pmid' => $work->pmid,
            'doi' => $work->doi,
            'journal' => $work->journal,
            'publication_date' => $work->publicationDate,
            'volume' => $work->volume,
            'issue' => $work->issue,
            'pages' => $work->pages,
            'authors' => $work->authors,
            'source_apis' => [$source],
            'researchers' => [$researcherId],
            'verification_status' => VerificationStatus::Candidate->value,
        ], static fn (mixed $value): bool => $value !== null && $value !== []));
        $entry->save();

        return self::CREATED;
    }

    /**
     * Add a source and a researcher to a stored publication.
     *
     * @param  StoredEntry  $entry  The stored publication.
     * @param  string  $source  The source handle to add.
     * @param  string  $researcherId  The researcher id to add.
     * @return string `UPDATED` when either was new, otherwise `UNCHANGED`.
     */
    private function merge(StoredEntry $entry, string $source, string $researcherId): string
    {
        // Union the stored lists with the new values
        $sources = self::strings($entry->get('source_apis'));
        $researchers = self::strings($entry->get('researchers'));
        if (in_array($source, $sources, true) && in_array($researcherId, $researchers, true)) {
            return self::UNCHANGED;
        }

        // Save the lists with each value once
        $entry->set('source_apis', array_values(array_unique([...$sources, $source])));
        $entry->set('researchers', array_values(array_unique([...$researchers, $researcherId])));
        $entry->save();

        return self::UPDATED;
    }

    /**
     * Read a stored list as strings.
     *
     * @param  mixed  $value  The stored field value.
     * @return list<string> The string items, or an empty list when the value is not a list.
     */
    private static function strings(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, is_string(...))) : [];
    }
}
