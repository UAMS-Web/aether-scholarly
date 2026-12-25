<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Scholarly\Tests;

use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\File;
use Statamic\Facades\Stache;
use Statamic\Testing\AddonTestCase;
use UAMSWeb\Aether\Scholarly\ServiceProvider;

/**
 * Base class for the Integration suite: boots a minimal Statamic through
 * Orchestra Testbench with this add-on's provider registered.
 */
abstract class TestCase extends AddonTestCase
{
    /**
     * The add-on provider Statamic's test case registers before each test.
     *
     * @var string Class name of this add-on's service provider.
     */
    protected string $addonServiceProvider = ServiceProvider::class;

    /**
     * The directory this test's Stache stores write to.
     */
    private string $stacheRoot = '';

    /**
     * Keep every Stache item a test saves in a directory of its own.
     *
     * Statamic's default store directories sit under one shared fixtures directory,
     * so a collection one test saves is still there for the next, and parallel
     * workers would write to the same files. The directory is unique per test and
     * removed in `tearDown()`.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        // Point each Stache store at this test's directory, one subdirectory per store
        Stache::stores()->each(function ($store): void {
            $store->directory($this->stacheRoot().'/'.$store->key());
        });
    }

    /**
     * The directory this test's Stache stores and search indexes write to.
     *
     * @return string The absolute path, unique to this test.
     */
    protected function stacheRoot(): string
    {
        // Fix the directory the first time it is asked for, which is while the application is configured
        if ($this->stacheRoot === '') {
            $this->stacheRoot = sys_get_temp_dir().'/scholarly-stache-'.uniqid('', true);
        }

        return $this->stacheRoot;
    }

    /**
     * Remove the Stache directory this test wrote to.
     */
    #[\Override]
    protected function tearDown(): void
    {
        // Delete what the test saved, then let the framework tear down
        File::deleteDirectory($this->stacheRoot);

        parent::tearDown();
    }

    /**
     * Give each parallel worker its own add-on manifest.
     *
     * Testbench's workers share one application skeleton, and Testbench gives each
     * its own `services.php` and `packages.php` but not Statamic's `addons.php`.
     * On Windows two workers rewriting that file at once can fail with "Access is
     * denied" (UAMS-Web/aether-logo-list#89). Statamic reads `STATAMIC_ADDONS_CACHE`
     * when its provider registers, so it is set on every boot before that:
     * Testbench calls this method ahead of registering providers, while
     * `getEnvironmentSetUp()` runs after they have registered.
     *
     * @param  Application  $app  The application being configured.
     * @return array<int, class-string> The providers to register, in boot order.
     */
    #[\Override]
    protected function getPackageProviders($app)
    {
        // Point Statamic's add-on manifest at this worker's file, if any
        $manifest = self::addonsCachePath($_SERVER['TEST_TOKEN'] ?? null);
        if ($manifest !== null) {
            $_SERVER['STATAMIC_ADDONS_CACHE'] = $manifest;
        }

        return parent::getPackageProviders($app);
    }

    /**
     * Give each parallel worker its own license-check cache, after Statamic's
     * test case sets the shared one.
     *
     * Every authenticated Control Panel page asks Statamic's license check, which
     * takes a file lock in the `outpost` cache store. Statamic's `AddonTestCase`
     * points that store at one directory for every worker, so on Windows a worker
     * opening the lock file while another holds it fails with "Permission denied",
     * failing whichever test was rendering a page (UAMS-Web/aether-multisite-forms#126). A directory per worker
     * keeps the lock and the cached response apart, and still keeps the response
     * between tests, so the check does not reach the network on every test.
     *
     * Statamic sets the store here rather than in `defineEnvironment()`, which runs
     * first, so the override must follow the parent call.
     *
     * @param  Application  $app  The application being configured.
     */
    #[\Override]
    protected function getEnvironmentSetUp($app): void
    {
        // Let Statamic's test case configure the environment first
        parent::getEnvironmentSetUp($app);

        // Point the license-check cache at this worker's directory, if any
        $path = self::outpostCachePath($_SERVER['TEST_TOKEN'] ?? null);
        if ($path !== null) {
            $app['config']->set('cache.stores.outpost.path', $path);
        }

        // Keep every local search index in this test's directory, the Control Panel index
        // Statamic adds without configuration included. Saving an entry updates the indexes,
        // and an index's `save()` creates its directory with an exists check followed by a plain
        // `mkdir()`, so parallel workers sharing the skeleton's `storage/statamic/search` can both
        // pass the check and the loser fails with "File exists" (#68).
        $app['config']->set('statamic.search.drivers.local.path', $this->stacheRoot().'/search');
    }

    /**
     * The license-check cache directory for a parallel worker token, or null
     * outside a parallel run.
     *
     * @param  mixed  $token  The parallel worker token, or null outside a parallel run.
     * @return ?string The worker's cache directory, or null without a usable token.
     */
    public static function outpostCachePath(mixed $token): ?string
    {
        return is_string($token) || is_int($token) ? storage_path("framework/cache/outpost-data-{$token}") : null;
    }

    /**
     * The add-on manifest path for a parallel worker token, or null outside a
     * parallel run. It is relative to the application's base path, because
     * Statamic treats a Windows drive path as relative.
     *
     * @param  mixed  $token  The parallel worker token, or null outside a parallel run.
     * @return ?string The worker's manifest path, or null without a usable token.
     */
    public static function addonsCachePath(mixed $token): ?string
    {
        return is_string($token) || is_int($token) ? "bootstrap/cache/test_{$token}_addons.php" : null;
    }

    /**
     * Give the application an encryption key, which a Control Panel request
     * needs for its session, and register the REST and GraphQL routes.
     *
     * @param  Application  $app  The application being configured.
     */
    protected function defineEnvironment($app): void
    {
        // Set an encryption key for the session
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));

        // Statamic registers the REST and GraphQL routes while booting, and only when
        // enabled, so they are enabled here; which resources they expose, and the Pro
        // edition they require, are read per request and left to each test.
        $app['config']->set('statamic.api.enabled', true);
        $app['config']->set('statamic.graphql.enabled', true);
    }
}
