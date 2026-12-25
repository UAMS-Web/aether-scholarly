<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Scholarly\Scoring;

use Statamic\Entries\Entry as StoredEntry;
use UAMSWeb\Aether\Scholarly\Publications\PublicationRepository;
use UAMSWeb\Aether\Scholarly\Publications\VerificationStatus;
use UAMSWeb\Aether\Scholarly\Publications\WorkRecord;

/**
 * Builds a researcher's scorer from the publications stored for them.
 *
 * Nothing is stored beside the publications: the fingerprint is read from the
 * researcher's approved works, so confirming a candidate enriches the next
 * run, and the rejected works are the namesakes the weights learn from.
 */
final readonly class ScorerFactory
{
    /**
     * @param  PublicationRepository  $repository  The lookup of a researcher's stored publications.
     */
    public function __construct(private PublicationRepository $repository) {}

    /**
     * Build the scorer for a researcher.
     *
     * @param  StoredEntry  $researcher  The researcher entry.
     * @param  bool  $anchored  Whether the source matches by a hard identifier.
     * @return ResearcherScorer The scorer.
     */
    public function for(StoredEntry $researcher, bool $anchored): ResearcherScorer
    {
        $surname = $this->surname($researcher);

        // Learn from the approved works and the rejected ones
        $approved = [];
        $rejected = [];
        $id = $researcher->id();
        foreach (is_string($id) ? $this->repository->forResearcher($id) : [] as $publication) {
            $work = self::work($publication);
            match ($publication->get('verification_status')) {
                VerificationStatus::Approved->value => $approved[] = $work,
                VerificationStatus::Rejected->value => $rejected[] = $work,
                default => null,
            };
        }

        $fingerprint = Fingerprint::fromWorks($approved, $surname);
        [$weights, $calibrator] = $this->learn($approved, $rejected, $surname);

        $threshold = $researcher->get('scholarly_auto_approve_threshold');
        $floor = config('aether-scholarly.discard_floor', 0.1);

        return new ResearcherScorer(
            $fingerprint,
            $weights,
            $calibrator,
            $surname,
            $this->commonness($surname),
            is_numeric($threshold) ? (float) $threshold : null,
            is_numeric($floor) ? (float) $floor : 0.1,
            $anchored,
        );
    }

    /**
     * Read a stored publication as a work record.
     *
     * @param  StoredEntry  $publication  The stored publication.
     * @return WorkRecord The record.
     */
    public static function work(StoredEntry $publication): WorkRecord
    {
        $authors = [];
        $stored = $publication->get('authors');
        foreach (is_array($stored) ? $stored : [] as $author) {
            if (is_array($author) && is_string($author['name'] ?? null)) {
                $authors[] = ['name' => $author['name'], 'affiliation' => is_string($author['affiliation'] ?? null) ? $author['affiliation'] : null];
            }
        }

        $mesh = $publication->get('mesh_terms');
        $title = $publication->get('title');
        $journal = $publication->get('journal');
        $date = $publication->get('publication_date');

        return new WorkRecord(
            is_string($title) ? $title : '',
            null,
            null,
            is_string($journal) ? $journal : null,
            is_string($date) ? $date : null,
            authors: $authors,
            meshTerms: is_array($mesh) ? array_values(array_filter($mesh, is_string(...))) : [],
        );
    }

    /**
     * Learn the signal weights and the calibration from labeled works.
     *
     * Each confirmed work is scored against a fingerprint of the others, so it
     * is not matched against itself.
     *
     * @param  list<WorkRecord>  $approved  The confirmed works.
     * @param  list<WorkRecord>  $rejected  The rejected works.
     * @param  string  $surname  The researcher's lowercased surname.
     * @return array{0: array<string, float>, 1: Calibrator} The weights and the calibrator.
     */
    private function learn(array $approved, array $rejected, string $surname): array
    {
        // With too little history keep the prior weights and the raw score
        if (count($approved) < ResearcherScorer::MINIMUM_CONFIRMED || $rejected === []) {
            return [ResearcherScorer::PRIOR_WEIGHTS, Calibrator::identity()];
        }

        // Score each confirmed work against the others, and each rejected work against all of them
        $full = Fingerprint::fromWorks($approved, $surname);
        $positive = [];
        foreach (array_keys($approved) as $index) {
            $others = $approved;
            unset($others[$index]);
            $positive[] = ResearcherScorer::signals(Fingerprint::fromWorks(array_values($others), $surname), $surname, $approved[$index], 1);
        }

        $negative = array_map(static fn (WorkRecord $work): array => ResearcherScorer::signals($full, $surname, $work, 1), $rejected);

        // A signal's weight is how much higher confirmed works score on it than rejected ones, never below zero
        $separation = [];
        foreach (array_keys(ResearcherScorer::PRIOR_WEIGHTS) as $name) {
            $separation[$name] = max(0.0, self::mean($positive, $name) - self::mean($negative, $name));
        }

        $total = array_sum($separation);
        $weights = $total > 0 ? array_map(static fn (float $value): float => $value / $total, $separation) : ResearcherScorer::PRIOR_WEIGHTS;

        // Calibrate the weighted scores against the labels
        $scorer = new ResearcherScorer($full, $weights, Calibrator::identity(), $surname, 0.0, null, 0.0, false);
        $samples = [];
        foreach ($approved as $index => $work) {
            $others = $approved;
            unset($others[$index]);
            $left = new ResearcherScorer(Fingerprint::fromWorks(array_values($others), $surname), $weights, Calibrator::identity(), $surname, 0.0, null, 0.0, false);
            $samples[] = ['raw' => $left->raw($work, 1), 'confirmed' => true];
        }

        foreach ($rejected as $work) {
            $samples[] = ['raw' => $scorer->raw($work, 1), 'confirmed' => false];
        }

        return [$weights, Calibrator::fit($samples)];
    }

    /**
     * The mean of one signal over a set of scored works.
     *
     * @param  list<array<string, float>>  $scored  The signals of each work.
     * @param  string  $name  The signal name.
     * @return float The mean.
     */
    private static function mean(array $scored, string $name): float
    {
        return array_sum(array_column($scored, $name)) / max(count($scored), 1);
    }

    /**
     * The researcher's lowercased surname.
     *
     * @param  StoredEntry  $researcher  The researcher entry.
     * @return string The first word of the PubMed author string, otherwise the last word of the title, otherwise an empty string.
     */
    private function surname(StoredEntry $researcher): string
    {
        $authorString = $researcher->get('pubmed_author_string');
        if (is_string($authorString) && trim($authorString) !== '') {
            return explode(' ', Fingerprint::clean($authorString))[0];
        }

        // Otherwise take the last word of the entry title, which names the researcher
        $title = $researcher->get('title');
        $words = explode(' ', Fingerprint::clean(is_string($title) ? $title : ''));

        return $words[count($words) - 1];
    }

    /**
     * How common a surname is, from the configured table.
     *
     * @param  string  $surname  The lowercased surname.
     * @return float 0 for an unlisted surname, rising to 1 at 10,000 people per million.
     */
    private function commonness(string $surname): float
    {
        $table = config('aether-scholarly.surname_prevalence', []);
        $count = is_array($table) ? ($table[$surname] ?? 0) : 0;

        return is_numeric($count) && $count > 0 ? min(1.0, log10(1 + (float) $count) / 4) : 0.0;
    }
}
