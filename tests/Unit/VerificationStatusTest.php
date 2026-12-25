<?php

declare(strict_types=1);

use UAMSWeb\Aether\Scholarly\Publications\VerificationStatus;

/**
 * The verification states a publication can hold.
 *
 * @command  vendor/bin/pest tests/Unit/VerificationStatusTest.php
 */
it('has exactly the candidate, approved and rejected states', function (): void {
    // Read the stored value of every case
    $values = array_map(static fn (VerificationStatus $status): string => $status->value, VerificationStatus::cases());

    // Expect the three states #1 names, in the order a publication moves through them
    expect($values)->toBe(['candidate', 'approved', 'rejected']);
});

it('reads a stored value back as its case and refuses an unknown one', function (string $stored, ?VerificationStatus $expected): void {
    // Expect a stored value to resolve to its case, and a value outside the set to resolve to none
    expect(VerificationStatus::tryFrom($stored))->toBe($expected);
})->with([
    'candidate' => ['candidate', VerificationStatus::Candidate],
    'approved' => ['approved', VerificationStatus::Approved],
    'rejected' => ['rejected', VerificationStatus::Rejected],
    'unknown' => ['pending', null],
    'different case' => ['Approved', null],
]);
