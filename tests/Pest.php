<?php

/**
 * Pest configuration for the add-on.
 *
 * Integration tests boot a minimal Statamic through Orchestra Testbench via
 * `Tests\TestCase`; Unit tests stay on PHPUnit's own base class and boot
 * nothing. Shared helpers and custom expectations go here when the suite
 * grows them.
 */

declare(strict_types=1);

use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use UAMSWeb\Aether\Scholarly\Tests\TestCase;

// Keep every Stache item an Integration test saves off the disk, so tests leave no content behind
pest()->extend(TestCase::class)->use(PreventsSavingStacheItemsToDisk::class)->in('Integration');
