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
     * @param  list<array{signal: string, label: string, value: float, weight: float, contribution: float, reason: string}>  $breakdown  What each signal contributed to the raw score, empty when the candidate was not scored by signals.
     * @param  bool  $anchored  Whether a hard identifier matched, which skips the signals.
     */
    public function __construct(public ?float $score, public Band $band, public array $breakdown = [], public bool $anchored = false) {}

    /**
     * The form the review panel reads, stored with the publication.
     *
     * @return array{band: string, anchored: bool, signals: list<array{signal: string, label: string, value: float, weight: float, contribution: float, reason: string}>} The band, whether a hard identifier matched, and the signals.
     */
    public function toArray(): array
    {
        return ['band' => $this->band->value, 'anchored' => $this->anchored, 'signals' => $this->breakdown];
    }
}
