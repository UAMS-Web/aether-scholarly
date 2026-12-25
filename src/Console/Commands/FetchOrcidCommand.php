<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Scholarly\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Statamic\Entries\Entry as StoredEntry;
use Statamic\Facades\Entry;
use UAMSWeb\Aether\Scholarly\Publications\PublicationWriter;
use UAMSWeb\Aether\Scholarly\Sources\OrcidClient;
use UAMSWeb\Aether\Scholarly\Sources\SourceException;

/**
 * Fetches each researcher's works from ORCID and stores them as candidates.
 *
 * A researcher is an entry in one of the collections `researcher_collections`
 * names, with an `orcid_id`. One researcher's failure is reported and does not
 * stop the others, and leaves that researcher's `scholarly_last_fetched` as it
 * was, so the next run retries.
 */
#[Description('Fetch publications from ORCID for every researcher with an ORCID iD')]
#[Signature('scholarly:fetch-orcid')]
final class FetchOrcidCommand extends Command
{
    /**
     * Fetch and store the works of every researcher.
     *
     * @param  OrcidClient  $client  The ORCID client.
     * @param  PublicationWriter  $writer  The writer that stores each work.
     * @return int Failure when any researcher failed, otherwise success.
     */
    public function handle(OrcidClient $client, PublicationWriter $writer): int
    {
        $counts = [
            PublicationWriter::CREATED => 0,
            PublicationWriter::UPDATED => 0,
            PublicationWriter::UNCHANGED => 0,
        ];
        $skipped = 0;
        $unidentified = 0;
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

                // Skip a researcher without an ORCID iD
                $orcid = $researcher->get('orcid_id');
                if (! is_string($orcid) || trim($orcid) === '') {
                    $skipped++;

                    continue;
                }

                // Fetch the works, and report a failure by researcher and iD
                $orcid = trim($orcid);
                try {
                    $works = $client->works($orcid);
                } catch (SourceException $exception) {
                    $title = $researcher->get('title');
                    $this->components->warn(sprintf('%s (%s): %s', is_string($title) ? $title : $id, $orcid, $exception->getMessage()));
                    $failed++;

                    continue;
                }

                // Store each work that has an identifier to deduplicate on
                foreach ($works as $work) {
                    if (! $work->isIdentifiable()) {
                        $unidentified++;

                        continue;
                    }

                    $counts[$writer->store($work, 'orcid', $id)]++;
                }

                // Record the fetch only after every work was stored
                $researcher->set('scholarly_last_fetched', now()->format('Y-m-d H:i'));
                $researcher->save();
            }
        }

        // Report the totals
        $this->components->info(sprintf(
            'Created %d, updated %d, unchanged %d. Skipped %d without an ORCID iD, %d works without a PubMed id or DOI, %d failed.',
            $counts[PublicationWriter::CREATED],
            $counts[PublicationWriter::UPDATED],
            $counts[PublicationWriter::UNCHANGED],
            $skipped,
            $unidentified,
            $failed,
        ));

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
