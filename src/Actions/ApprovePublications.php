<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Scholarly\Actions;

use UAMSWeb\Aether\Scholarly\Publications\VerificationStatus;

/**
 * Approves publications from the collection listing.
 */
final class ApprovePublications extends DecidePublications
{
    /**
     * @var string
     */
    protected $icon = 'check';

    public static function title(): string
    {
        return 'Approve';
    }

    public function buttonText(): string
    {
        return 'Approve|Approve :count publications';
    }

    public function confirmationText(): string
    {
        return 'Approve this publication?|Approve these :count publications?';
    }

    protected function status(): VerificationStatus
    {
        return VerificationStatus::Approved;
    }
}
