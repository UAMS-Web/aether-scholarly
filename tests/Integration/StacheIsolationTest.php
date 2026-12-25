<?php

declare(strict_types=1);

use Statamic\Entries\Collection as StoredCollection;
use Statamic\Entries\Entry as StoredEntry;
use Statamic\Facades\Search;
use Statamic\Facades\Stache;
use Statamic\Search\Comb\Index as CombIndex;

/**
 * Each test writes the Stache and the search index to a directory of its own.
 *
 * Saving an entry updates the local search index, which creates its directory with
 * an exists check followed by a plain `mkdir()`. Workers sharing that directory race
 * on the check and the loser fails with `mkdir(): File exists` (#68).
 *
 * @command  vendor/bin/pest tests/Integration/StacheIsolationTest.php
 */
it("points every Stache store and search index at a directory under this test's root", function (): void {
    // Read the test's root, which only the test case knows, with forward slashes as the stores normalize to on Windows
    $root = str_replace('\\', '/', (fn (): string => $this->stacheRoot())->call($this));

    // Expect a root of its own under the system temp directory
    expect($root)->toStartWith(str_replace('\\', '/', sys_get_temp_dir()).'/scholarly-stache-');

    // Expect every store inside it
    foreach (Stache::stores() as $store) {
        expect($store->directory())->toStartWith($root.'/');
    }

    // Expect every local search index inside it, the default and the Control Panel one, never in the skeleton's shared storage
    foreach (['default', 'cp'] as $name) {
        $index = Search::index($name);
        expect($index)->toBeInstanceOf(CombIndex::class);
        $path = $index instanceof CombIndex ? $index->path() : null;
        $path = is_string($path) ? $path : '';
        expect(str_replace('\\', '/', $path))->toBe($root.'/search/'.$name.'.json');
    }
});

it('writes the search index into the test directory when an entry is saved', function (): void {
    // Save an entry, which updates the default index
    $collection = new StoredCollection;
    $collection->handle('pages');
    $collection->title('Pages');
    $collection->save();

    $entry = new StoredEntry;
    $entry->collection('pages');
    $entry->id('one');
    $entry->slug('one');
    $entry->data(['title' => 'One']);
    $entry->save();

    // Expect the index file under the test's own directory
    $index = Search::index();
    $path = $index instanceof CombIndex ? $index->path() : null;
    $path = is_string($path) ? $path : '';
    expect(str_replace('\\', '/', $path))->toStartWith(str_replace('\\', '/', sys_get_temp_dir()).'/scholarly-stache-')
        ->and(is_file($path))->toBeTrue();
});
