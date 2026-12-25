<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Scholarly\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Statamic\Entries\Entry as StoredEntry;
use Statamic\Facades\Entry;
use UAMSWeb\Aether\Scholarly\Import\PublicationImporter;
use UAMSWeb\Aether\Scholarly\Notifications\VerifierNotifier;

/**
 * Imports a BibTeX or CSV export as candidate publications for one researcher.
 *
 * The format comes from the file extension: `.bib` or `.csv`. Imported works
 * are never approved, and a work already stored is merged, not added twice.
 */
#[Description('Import a BibTeX or CSV file as candidate publications for a researcher')]
#[Signature('scholarly:import {file : The path to a .bib or .csv file} {--researcher= : The id of the researcher entry the works belong to}')]
final class ImportCommand extends Command
{
    /**
     * Import the file.
     *
     * @param  PublicationImporter  $importer  The importer.
     * @return int Failure when the file, its format or the researcher cannot be used, otherwise success.
     */
    public function handle(PublicationImporter $importer): int
    {
        // Read the file and its format
        $path = $this->argument('file');
        $path = is_string($path) ? $path : '';

        $format = match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'bib' => 'bibtex',
            'csv' => 'csv',
            default => null,
        };
        if ($format === null) {
            $this->components->error('The file must end in .bib or .csv.');

            return self::FAILURE;
        }

        $contents = is_file($path) ? file_get_contents($path) : false;
        if ($contents === false) {
            $this->components->error("The file {$path} could not be read.");

            return self::FAILURE;
        }

        // The works belong to one researcher, who must exist
        $id = $this->option('researcher');
        $researcher = is_string($id) && $id !== '' ? Entry::find($id) : null;
        if (! $researcher instanceof StoredEntry) {
            $this->components->error('Pass --researcher with the id of an existing researcher entry.');

            return self::FAILURE;
        }

        // Import, then report each unreadable entry by line
        $result = $importer->import($contents, $format, $id);
        foreach ($result['problems'] as $problem) {
            $this->components->warn($problem);
        }

        $this->components->info(sprintf(
            'Created %d, updated %d, unchanged %d. %d could not be read.',
            $result['created'],
            $result['updated'],
            $result['unchanged'],
            count($result['problems']),
        ));

        // Tell verifiers about the new candidates, unless a daily digest will
        $notifier = app(VerifierNotifier::class);
        if ($notifier->immediate()) {
            $notifier->sweep();
        }

        return self::SUCCESS;
    }
}
