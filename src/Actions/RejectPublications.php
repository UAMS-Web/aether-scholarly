<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Scholarly\Actions;

use UAMSWeb\Aether\Scholarly\Publications\VerificationStatus;

/**
 * Rejects publications from the collection listing.
 */
final class RejectPublications extends DecidePublications
{
    /**
     * @var string
     */
    protected $icon = 'x';

    /**
     * @var bool
     */
    protected $dangerous = true;

    public static function title(): string
    {
        return 'Reject';
    }

    public function buttonText(): string
    {
        return 'Reject|Reject :count publications';
    }

    public function confirmationText(): string
    {
        return 'Reject this publication? It stays rejected when a later fetch finds it again.|Reject these :count publications? They stay rejected when a later fetch finds them again.';
    }

    protected function status(): VerificationStatus
    {
        return VerificationStatus::Rejected;
    }
}
