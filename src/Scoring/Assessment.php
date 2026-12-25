<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Scholarly\Scoring;

/**
 * The outcome of scoring one candidate.
 */
final readonly class Assessment
{
    /**
     * @param  ?float  $score  The calibrated probability that the candidate belongs to the researcher, from 0 to 1, or null when the researcher has no confirmed works to compare with.
     * @param  Band  $band  What the score decides.
     */
    public function __construct(public ?float $score, public Band $band) {}
}
