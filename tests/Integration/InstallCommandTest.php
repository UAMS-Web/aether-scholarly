<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Illuminate\Testing\PendingCommand;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Collection;
use UAMSWeb\Aether\Scholarly\Tests\TestCase;

/**
 * `scholarly:install` creates the `publications` collection and its blueprint once.
 *
 * @command  vendor/bin/pest tests/Integration/InstallCommandTest.php
 */
/**
 * Start `scholarly:install` as a command whose output can be asserted.
 *
 * @param  TestCase  $test  The running test.
 * @return PendingCommand The command, not yet run.
 */
function installCommand(TestCase $test): PendingCommand
{
    // Fail the test with a clear message rather than a call on an exit status
    $command = $test->artisan('scholarly:install');

    return $command instanceof PendingCommand ? $command : throw new RuntimeException('The install command ran before its output was asserted.');
}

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
    installCommand($this)->expectsOutputToContain('Created the publications collection.')
        ->expectsOutputToContain('Created the publication blueprint.')
        ->assertSuccessful();
    expect(Collection::findByHandle('publications')?->title())->toBe('Publications')
        ->and(File::get($target))->toBe(File::get(__DIR__.'/../../resources/blueprints/publication.yaml'));

    // Edit the host's copy, run again, and expect the report of both and the edit kept
    File::put($target, "title: Edited\n");
    installCommand($this)->expectsOutputToContain('The publications collection already exists.')
        ->expectsOutputToContain('The publication blueprint already exists.')
        ->assertSuccessful();
    expect(File::get($target))->toBe("title: Edited\n");
});
