<?php

declare(strict_types=1);

use UAMSWeb\Aether\Scholarly\Publications\PublicationRepository;

/**
 * Two sources that report one DOI in different cases name one publication.
 *
 * @command  vendor/bin/pest tests/Unit/NormalizeDoiTest.php
 */
it('lowercases a DOI and trims the whitespace around it', function (string $reported, string $expected): void {
    // Expect the normalized form a writer stores and a lookup compares
    expect(PublicationRepository::normalizeDoi($reported))->toBe($expected);
})->with([
    'upper case' => ['10.1000/ABC.123', '10.1000/abc.123'],
    'surrounding whitespace' => ["  10.1000/abc.123\n", '10.1000/abc.123'],
    'already normalized' => ['10.1000/abc.123', '10.1000/abc.123'],
]);
