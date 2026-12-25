<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Scholarly\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Statamic\Entries\Collection as StoredCollection;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;
use UAMSWeb\Aether\Scholarly\Publications\PublicationRepository;

/**
 * Creates the `publications` collection the add-on owns, with its blueprint.
 *
 * Statamic keeps a collection as a file in the host's content and resolves its
 * blueprint from the host's `resources/blueprints/collections/<handle>`, so the
 * add-on cannot declare either in code. The command writes each one only when it
 * is missing, so it is safe to run again and never overwrites a host's edits.
 */
#[Description('Create the publications collection and its blueprint where they are missing')]
#[Signature('scholarly:install')]
final class InstallCommand extends Command
{
    /**
     * Create the collection and its blueprint when they are missing.
     *
     * @return int The command exit status, always success.
     */
    public function handle(): int
    {
        // Create the collection that holds every fetched publication, unless it exists
        if (Collection::findByHandle(PublicationRepository::COLLECTION) === null) {
            $collection = new StoredCollection;
            $collection->handle(PublicationRepository::COLLECTION);
            $collection->title('Publications');
            $collection->save();
            $this->components->info('Created the publications collection.');
        } else {
            $this->components->info('The publications collection already exists.');
        }

        // Copy the blueprint into the host, unless the host already has one to keep
        $target = Blueprint::directory().'/collections/'.PublicationRepository::COLLECTION.'/publication.yaml';
        if (File::exists($target)) {
            $this->components->info('The publication blueprint already exists.');

            return self::SUCCESS;
        }

        File::ensureDirectoryExists(dirname($target));
        File::copy(__DIR__.'/../../../resources/blueprints/publication.yaml', $target);
        $this->components->info('Created the publication blueprint.');

        return self::SUCCESS;
    }
}
