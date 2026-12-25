<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;

/**
 * `scholarly:install` creates the `publications` collection and its blueprint once.
 *
 * @command  vendor/bin/pest tests/Integration/InstallCommandTest.php
 */
beforeEach(function (): void {
    // Give the test its own blueprint directory, unique to the worker, so no test touches the shared skeleton
    $this->blueprints = sys_get_temp_dir().'/scholarly-blueprints-'.uniqid('', true);
    Blueprint::setDirectory($this->blueprints);
});

afterEach(function (): void {
    // Remove the directory the test wrote to
    File::deleteDirectory($this->blueprints);
});

it('creates the collection and the blueprint, and leaves both alone on a second run', function (): void {
    // Expect the collection and the blueprint to be absent before the first run
    $target = $this->blueprints.'/collections/publications/publication.yaml';
    expect(Collection::findByHandle('publications'))->toBeNull()
        ->and(File::exists($target))->toBeFalse();

    // Run the command and expect it to create both
    $this->artisan('scholarly:install')
        ->expectsOutputToContain('Created the publications collection.')
        ->expectsOutputToContain('Created the publication blueprint.')
        ->assertSuccessful();
    expect(Collection::findByHandle('publications')?->title())->toBe('Publications')
        ->and(File::get($target))->toBe(File::get(__DIR__.'/../../resources/blueprints/publication.yaml'));

    // Edit the host's copy, run again, and expect the report of both and the edit kept
    File::put($target, "title: Edited\n");
    $this->artisan('scholarly:install')
        ->expectsOutputToContain('The publications collection already exists.')
        ->expectsOutputToContain('The publication blueprint already exists.')
        ->assertSuccessful();
    expect(File::get($target))->toBe("title: Edited\n");
});
