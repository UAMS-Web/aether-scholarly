<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Scholarly\Console\Commands;

use Illuminate\Console\Command;
use Statamic\Entries\Entry as StoredEntry;
use Statamic\Facades\Entry;
use UAMSWeb\Aether\Scholarly\Notifications\VerifierNotifier;
use UAMSWeb\Aether\Scholarly\Publications\PublicationWriter;
use UAMSWeb\Aether\Scholarly\Publications\WorkRecord;
use UAMSWeb\Aether\Scholarly\Scoring\ScorerFactory;
use UAMSWeb\Aether\Scholarly\Sources\SourceException;

/**
 * The shared run of a command that fetches each researcher's works from one source.
 *
 * A researcher is an entry in one of the collections `researcher_collections`
 * names, with the source's identifier field set. One researcher's failure is
 * reported by researcher and identifier and does not stop the others, and it
 * leaves that researcher's `scholarly_last_fetched` as it was, so the next run
 * retries.
 */
abstract class FetchSourceCommand extends Command
{
    /**
     * The source handle recorded in a publication's `source_apis`.
     *
     * @return string The handle, for example `orcid`.
     */
    abstract protected function source(): string;

    /**
     * The researcher field holding the identifier the source is queried with.
     *
     * @return string The field handle, for example `orcid_id`.
     */
    abstract protected function identifierField(): string;

    /**
     * What a researcher without the identifier lacks, for the skipped count.
     *
     * @return string The phrase, for example `an ORCID iD`.
     */
    abstract protected function identifierLabel(): string;

    /**
     * Whether the source matches a researcher by a hard identifier, so its works skip scoring.
     *
     * @return bool True for a source queried by an identifier such as an ORCID iD, false for a name search.
     */
    protected function anchored(): bool
    {
        return false;
    }

    /**
     * Fetch the works of one researcher.
     *
     * @param  string  $identifier  The researcher's identifier for this source.
     * @return array{works: list<WorkRecord>, problems: list<string>} The works, and a description of each record that could not be read.
     *
     * @throws SourceException When the source cannot be read at all.
     */
    abstract protected function fetch(string $identifier): array;

    /**
     * Fetch and store the works of every researcher.
     *
     * @param  PublicationWriter  $writer  The writer that stores each work.
     * @return int Failure when any researcher failed, otherwise success.
     */
    protected function process(PublicationWriter $writer): int
    {
        $counts = [
            PublicationWriter::CREATED => 0,
            PublicationWriter::UPDATED => 0,
            PublicationWriter::UNCHANGED => 0,
            PublicationWriter::DISCARDED => 0,
        ];
        $skipped = 0;
        $unidentified = 0;
        $malformed = 0;
        $failed = 0;

        // Visit every entry of every researcher collection
        foreach ($this->collections() as $collection) {
            foreach (Entry::whereCollection($collection) as $researcher) {
                if (! $researcher instanceof StoredEntry) {
                    continue;
                }

                // Skip an entry without an id, which a saved entry always has
                $id = $researcher->id();
                if (! is_string($id)) {
                    continue;
                }

                // Skip a researcher without the identifier
                $identifier = $researcher->get($this->identifierField());
                if (! is_string($identifier) || trim($identifier) === '') {
                    $skipped++;

                    continue;
                }

                // Fetch the works, and report a failure by researcher and identifier
                $identifier = trim($identifier);
                $title = $researcher->get('title');
                $name = is_string($title) ? $title : $id;
                try {
                    $fetched = $this->fetch($identifier);
                } catch (SourceException $exception) {
                    $this->components->warn(sprintf('%s (%s): %s', $name, $identifier, $exception->getMessage()));
                    $failed++;

                    continue;
                }

                // Report each record the source returned that could not be read
                foreach ($fetched['problems'] as $problem) {
                    $this->components->warn(sprintf('%s (%s): %s', $name, $identifier, $problem));
                    $malformed++;
                }

                // Score against what the researcher's confirmed and rejected works show
                $scorer = app(ScorerFactory::class)->for($researcher, $this->anchored());

                // Store each work that has an identifier to deduplicate on
                foreach ($fetched['works'] as $work) {
                    if (! $work->isIdentifiable()) {
                        $unidentified++;

                        continue;
                    }

                    $counts[$writer->store($work, $this->source(), $id, $scorer)]++;
                }

                // Record the fetch only after every work was stored
                $researcher->set('scholarly_last_fetched', now()->format('Y-m-d H:i'));
                $researcher->save();
            }
        }

        // Report the totals
        $this->components->info(sprintf(
            'Created %d, updated %d, unchanged %d. Skipped %d without %s, %d works without a PubMed id or DOI, %d discarded below the score floor, %d malformed records, %d failed.',
            $counts[PublicationWriter::CREATED],
            $counts[PublicationWriter::UPDATED],
            $counts[PublicationWriter::UNCHANGED],
            $skipped,
            $this->identifierLabel(),
            $unidentified,
            $counts[PublicationWriter::DISCARDED],
            $malformed,
            $failed,
        ));

        // Tell verifiers about the new candidates, unless a daily digest will
        $notifier = app(VerifierNotifier::class);
        if ($notifier->immediate()) {
            $notifier->sweep();
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * The handles of the collections that hold researchers.
     *
     * @return list<string> The configured handles, `people` by default.
     */
    private function collections(): array
    {
        $configured = config('aether-scholarly.researcher_collections', ['people']);

        return is_array($configured) ? array_values(array_filter($configured, is_string(...))) : [];
    }
}
