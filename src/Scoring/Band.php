<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Scholarly\Scoring;

/**
 * What a confidence score decides for a candidate.
 */
enum Band: string
{
    /**
     * The score is at or above the researcher's auto-approve threshold.
     */
    case AutoApprove = 'auto_approve';

    /**
     * The score is between the discard floor and the threshold, so a verifier decides.
     */
    case Queue = 'queue';

    /**
     * The score is below the discard floor and no hard identifier backs the candidate.
     */
    case Discard = 'discard';
}
