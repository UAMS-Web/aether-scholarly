<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Scholarly\Scoring;

use UAMSWeb\Aether\Scholarly\Publications\WorkRecord;

/**
 * Scores candidate works for one researcher.
 *
 * A hard-identifier match is certain and skips scoring. Any other candidate is
 * scored by how much it overlaps the researcher's fingerprint, with each
 * signal weighted by how well it separated the researcher's confirmed works
 * from their rejected ones, then calibrated and checked against the bands.
 */
final readonly class ResearcherScorer
{
    /**
     * The starting weight of each signal, used until a researcher has both confirmed and rejected works to learn from.
     *
     * @var array<string, float>
     */
    public const array PRIOR_WEIGHTS = [
        'coauthors' => 0.35,
        'affiliation' => 0.20,
        'mesh' => 0.20,
        'journal' => 0.10,
        'temporal' => 0.05,
        'agreement' => 0.10,
    ];

    /**
     * The fewest confirmed works weights are learned from.
     */
    public const int MINIMUM_CONFIRMED = 2;

    /**
     * The name each signal is shown under.
     *
     * @var array<string, string>
     */
    public const array LABELS = [
        'coauthors' => 'Co-authors',
        'affiliation' => 'Affiliation',
        'mesh' => 'MeSH terms',
        'journal' => 'Journal',
        'temporal' => 'Publication years',
        'agreement' => 'Source agreement',
    ];

    /**
     * The commonness at which a surname never auto-approves.
     */
    public const float COMMON_NAME = 0.75;

    /**
     * @param  Fingerprint  $fingerprint  What the researcher's confirmed works share.
     * @param  array<string, float>  $weights  The weight of each signal, summing to 1.
     * @param  Calibrator  $calibrator  Turns the weighted score into a probability.
     * @param  string  $surname  The researcher's lowercased surname.
     * @param  float  $commonness  How common the surname is, from 0 to 1.
     * @param  ?float  $threshold  The auto-approve threshold, or null for no auto-approval.
     * @param  float  $floor  The score below which an unanchored candidate is discarded.
     * @param  bool  $anchored  Whether the source matched the researcher by a hard identifier.
     */
    public function __construct(
        private Fingerprint $fingerprint,
        private array $weights,
        private Calibrator $calibrator,
        private string $surname,
        private float $commonness,
        private ?float $threshold,
        private float $floor,
        private bool $anchored,
    ) {}

    /**
     * Score a candidate.
     *
     * @param  WorkRecord  $work  The candidate.
     * @param  int  $sourceCount  How many distinct sources report it.
     * @return Assessment The score and its band.
     */
    public function assess(WorkRecord $work, int $sourceCount): Assessment
    {
        // A hard identifier is certain, so it skips the model
        if ($this->anchored) {
            return new Assessment(1.0, $this->threshold === null ? Band::Queue : Band::AutoApprove, [], true);
        }

        // With no confirmed works there is nothing to compare with, so the candidate waits for a verifier with no score
        if ($this->fingerprint->isEmpty()) {
            return new Assessment(null, Band::Queue);
        }

        $score = $this->calibrator->calibrate($this->raw($work, $sourceCount));

        // A discard needs a score below the floor; auto-approval needs a threshold, a score at it, and an uncommon name
        if ($score < $this->floor) {
            return new Assessment($score, Band::Discard, $this->breakdown($work, $sourceCount));
        }

        $approve = $this->threshold !== null && $score >= $this->threshold && $this->commonness < self::COMMON_NAME;

        return new Assessment($score, $approve ? Band::AutoApprove : Band::Queue, $this->breakdown($work, $sourceCount));
    }

    /**
     * The weighted, prevalence-adjusted score before calibration.
     *
     * @param  WorkRecord  $work  The candidate.
     * @param  int  $sourceCount  How many distinct sources report it.
     * @return float The raw score from 0 to 1.
     */
    public function raw(WorkRecord $work, int $sourceCount): float
    {
        $raw = 0.0;
        foreach (self::signals($this->fingerprint, $this->surname, $work, $sourceCount) as $name => $value) {
            $raw += ($this->weights[$name] ?? 0.0) * $value;
        }

        // A rare surname matching is stronger evidence than a common one
        return $raw * (1 - 0.3 * $this->commonness);
    }

    /**
     * What each signal contributed to the raw score, with a one-line reason.
     *
     * The contributions sum to the raw score, so they show what drove it before calibration.
     *
     * @param  WorkRecord  $work  The candidate.
     * @param  int  $sourceCount  How many distinct sources report it.
     * @return list<array{signal: string, label: string, value: float, weight: float, contribution: float, reason: string}> The signals in weight order.
     */
    public function breakdown(WorkRecord $work, int $sourceCount): array
    {
        $prevalence = 1 - 0.3 * $this->commonness;
        $rows = [];
        foreach (self::evaluate($this->fingerprint, $this->surname, $work, $sourceCount) as $name => $detail) {
            $weight = $this->weights[$name] ?? 0.0;
            $rows[] = [
                'signal' => $name,
                'label' => self::LABELS[$name],
                'value' => round($detail['value'], 4),
                'weight' => round($weight, 4),
                'contribution' => round($weight * $detail['value'] * $prevalence, 4),
                'reason' => $detail['reason'],
            ];
        }

        usort($rows, static fn (array $a, array $b): int => $b['contribution'] <=> $a['contribution']);

        return $rows;
    }

    /**
     * Each signal of a candidate against a fingerprint, from 0 to 1.
     *
     * @param  Fingerprint  $fingerprint  The researcher's fingerprint.
     * @param  string  $surname  The researcher's lowercased surname.
     * @param  WorkRecord  $work  The candidate.
     * @param  int  $sourceCount  How many distinct sources report it.
     * @return array<string, float> The signal values by name.
     */
    public static function signals(Fingerprint $fingerprint, string $surname, WorkRecord $work, int $sourceCount): array
    {
        return array_map(static fn (array $detail): float => $detail['value'], self::evaluate($fingerprint, $surname, $work, $sourceCount));
    }

    /**
     * Each signal's value and the reason for it.
     *
     * @param  Fingerprint  $fingerprint  The researcher's fingerprint.
     * @param  string  $surname  The researcher's lowercased surname.
     * @param  WorkRecord  $work  The candidate.
     * @param  int  $sourceCount  How many distinct sources report it.
     * @return array<string, array{value: float, reason: string}> The value, from 0 to 1, and the reason, by signal name.
     */
    private static function evaluate(Fingerprint $fingerprint, string $surname, WorkRecord $work, int $sourceCount): array
    {
        // Split the byline into the researcher and the co-authors
        $coauthors = [];
        $affiliations = [];
        foreach ($work->authors as $author) {
            if (Fingerprint::isSurname($author['name'], $surname)) {
                $affiliations[] = Fingerprint::clean($author['affiliation'] ?? '');
            } else {
                $coauthors[] = Fingerprint::authorKey($author['name']);
            }
        }

        $sharedCoauthors = count(array_filter($coauthors, static fn (string $key): bool => isset($fingerprint->coauthors[$key])));
        $mesh = array_map(Fingerprint::clean(...), $work->meshTerms);
        $sharedMesh = count(array_filter($mesh, static fn (string $term): bool => isset($fingerprint->mesh[$term])));
        $affiliated = array_filter($affiliations, static fn (string $text): bool => self::contains($fingerprint->affiliations, $text));
        $knownJournal = isset($fingerprint->journals[Fingerprint::clean($work->journal ?? '')]);
        [$temporal, $temporalReason] = self::temporal($fingerprint->years, $work->publicationDate);
        $agreeing = max(0, $sourceCount - 1);

        return [
            'coauthors' => [
                'value' => min(1.0, $sharedCoauthors / 3),
                'reason' => $sharedCoauthors === 0 ? 'No known co-authors appear.' : self::count($sharedCoauthors, 'known co-author appears', 'known co-authors appear').'.',
            ],
            'affiliation' => [
                'value' => $affiliated === [] ? 0.0 : 1.0,
                'reason' => $affiliated === [] ? 'No known affiliation matches.' : 'The affiliation matches a known one.',
            ],
            'mesh' => [
                'value' => $mesh === [] ? 0.0 : min(1.0, $sharedMesh / 3),
                'reason' => match (true) {
                    $mesh === [] => 'The work lists no MeSH terms.',
                    $sharedMesh === 0 => 'No known MeSH terms appear.',
                    default => self::count($sharedMesh, 'known MeSH term appears', 'known MeSH terms appear').'.',
                },
            ],
            'journal' => [
                'value' => $knownJournal ? 1.0 : 0.0,
                'reason' => $knownJournal ? 'A journal the researcher has published in.' : 'Not a journal the researcher has published in.',
            ],
            'temporal' => ['value' => $temporal, 'reason' => $temporalReason],
            'agreement' => [
                'value' => min(1.0, $agreeing / 2.0),
                'reason' => $agreeing === 0 ? 'Only one source reports it.' : self::count($agreeing + 1, 'source reports', 'sources report').' it.',
            ],
        ];
    }

    /**
     * A count with its noun, singular or plural.
     *
     * @param  int  $count  The number.
     * @param  string  $one  The phrase for one.
     * @param  string  $many  The phrase for any other number.
     * @return string The count and phrase, such as `3 known co-authors appear`.
     */
    private static function count(int $count, string $one, string $many): string
    {
        return $count.' '.($count === 1 ? $one : $many);
    }

    /**
     * Whether any known affiliation is inside an affiliation text, or the reverse.
     *
     * @param  array<string, true>  $known  The fingerprint's affiliations.
     * @param  string  $text  The candidate's normalized affiliation.
     * @return bool True when one contains the other.
     */
    private static function contains(array $known, string $text): bool
    {
        if ($text === '') {
            return false;
        }

        return array_any(array_keys($known), fn (string $affiliation): bool => str_contains($text, $affiliation) || str_contains($affiliation, $text));
    }

    /**
     * How close a publication year is to the years the researcher has published in.
     *
     * @param  list<int>  $years  The fingerprint's years.
     * @param  ?string  $date  The candidate's date as `YYYY-MM-DD`.
     * @return array{float, string} The value, 1 inside the range, falling to 0 ten years outside it, and 0 with no history or no date; and the reason.
     */
    private static function temporal(array $years, ?string $date): array
    {
        if ($years === [] || $date === null) {
            return [0.0, $date === null ? 'The work has no date.' : 'The researcher has no publishing history.'];
        }

        $year = (int) substr($date, 0, 4);
        $gap = max(min($years) - $year, $year - max($years), 0);

        return [max(0.0, 1 - $gap / 10), $gap === 0 ? 'Inside the years the researcher has published in.' : self::count($gap, 'year', 'years').' outside the years the researcher has published in.'];
    }
}
