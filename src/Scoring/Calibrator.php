<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Scholarly\Scoring;

/**
 * Turns a raw weighted score into a probability.
 *
 * It fits a non-decreasing step function to labeled history by pooling adjacent
 * violators: each step's value is the share of labeled candidates in it that
 * were confirmed, so 0.90 means about 90% of candidates scoring there were.
 * Without enough history it returns the raw score unchanged.
 */
final readonly class Calibrator
{
    /**
     * The fewest labeled candidates a fit needs.
     */
    public const int MINIMUM_SAMPLES = 10;

    /**
     * @param  list<array{upper: float, value: float}>  $steps  The fitted steps in increasing order of raw score, empty for the identity.
     */
    private function __construct(private array $steps) {}

    /**
     * A calibrator that returns the raw score.
     *
     * @return self The identity calibrator.
     */
    public static function identity(): self
    {
        return new self([]);
    }

    /**
     * Fit a calibrator to labeled raw scores.
     *
     * @param  list<array{raw: float, confirmed: bool}>  $samples  The raw score of each labeled candidate and whether it was confirmed.
     * @return self The fitted calibrator, or the identity when there are too few samples or only one label.
     */
    public static function fit(array $samples): self
    {
        // A fit needs enough samples of both labels
        $confirmed = count(array_filter($samples, static fn (array $sample): bool => $sample['confirmed']));
        if (count($samples) < self::MINIMUM_SAMPLES || $confirmed === 0 || $confirmed === count($samples)) {
            return self::identity();
        }

        // Start with one block per sample in raw order
        usort($samples, static fn (array $a, array $b): int => $a['raw'] <=> $b['raw']);
        $blocks = [];
        foreach ($samples as $sample) {
            $blocks[] = ['upper' => $sample['raw'], 'sum' => $sample['confirmed'] ? 1.0 : 0.0, 'count' => 1];

            // Pool the last two blocks while the rates decrease
            while (count($blocks) > 1) {
                $last = $blocks[count($blocks) - 1];
                $before = $blocks[count($blocks) - 2];
                if ($before['sum'] / $before['count'] <= $last['sum'] / $last['count']) {
                    break;
                }

                array_splice($blocks, -2, 2, [['upper' => $last['upper'], 'sum' => $before['sum'] + $last['sum'], 'count' => $before['count'] + $last['count']]]);
            }
        }

        return new self(array_map(
            static fn (array $block): array => ['upper' => $block['upper'], 'value' => $block['sum'] / $block['count']],
            $blocks,
        ));
    }

    /**
     * Calibrate a raw score.
     *
     * @param  float  $raw  The raw score from 0 to 1.
     * @return float The probability from 0 to 1.
     */
    public function calibrate(float $raw): float
    {
        // The identity leaves the score alone
        if ($this->steps === []) {
            return $raw;
        }

        // Read the first step whose upper bound covers the score, or the last step above them all
        foreach ($this->steps as $step) {
            if ($raw <= $step['upper']) {
                return $step['value'];
            }
        }

        return $this->steps[count($this->steps) - 1]['value'];
    }
}
