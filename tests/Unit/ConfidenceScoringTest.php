<?php

declare(strict_types=1);

use UAMSWeb\Aether\Scholarly\Publications\WorkRecord;
use UAMSWeb\Aether\Scholarly\Scoring\Assessment;
use UAMSWeb\Aether\Scholarly\Scoring\Band;
use UAMSWeb\Aether\Scholarly\Scoring\Calibrator;
use UAMSWeb\Aether\Scholarly\Scoring\Fingerprint;
use UAMSWeb\Aether\Scholarly\Scoring\ResearcherScorer;

/**
 * The confidence scorer compares a candidate with what a researcher's confirmed works share.
 *
 * @command  vendor/bin/pest tests/Unit/ConfidenceScoringTest.php
 */

/**
 * Build a work by the researcher McCoy.
 *
 * @param  string  $journal  The journal title.
 * @param  string  $date  The publication date.
 * @param  list<string>  $others  The other authors' names.
 * @param  list<string>  $mesh  The MeSH terms.
 * @param  string  $author  The researcher's byline name.
 * @return WorkRecord The work.
 */
function scoringWork(string $journal, string $date, array $others, array $mesh, string $author = 'Leonard M McCoy'): WorkRecord
{
    // Put the researcher first, with the affiliation the byline gives
    $authors = [['name' => $author, 'affiliation' => 'Department of Surgery, Example University.']];
    foreach ($others as $name) {
        $authors[] = ['name' => $name, 'affiliation' => null];
    }

    return new WorkRecord('A title', null, null, $journal, $date, authors: $authors, meshTerms: $mesh);
}

/**
 * The fingerprint of two confirmed works.
 *
 * @return Fingerprint The fingerprint.
 */
function scoringFingerprint(): Fingerprint
{
    return Fingerprint::fromWorks([
        scoringWork('Journal of Metabolic Surgery', '2019-01-01', ['Christine Chapel', 'James Kirk'], ['Gastric Bypass', 'Weight Loss']),
        scoringWork('Journal of Metabolic Surgery', '2021-01-01', ['Christine Chapel'], ['Gastric Bypass']),
    ], 'mccoy');
}

/**
 * A scorer over the fingerprint with the prior weights.
 *
 * @param  ?float  $threshold  The auto-approve threshold.
 * @param  float  $commonness  How common the surname is.
 * @param  bool  $anchored  Whether a hard identifier matched.
 * @return ResearcherScorer The scorer.
 */
function scoringScorer(?float $threshold, float $commonness = 0.0, bool $anchored = false): ResearcherScorer
{
    return new ResearcherScorer(scoringFingerprint(), ResearcherScorer::PRIOR_WEIGHTS, Calibrator::identity(), 'mccoy', $commonness, $threshold, 0.1, $anchored);
}

/**
 * The score of an assessment.
 *
 * @param  Assessment  $assessment  The assessment.
 * @return float The score.
 */
function scoringScore(Assessment $assessment): float
{
    return $assessment->score ?? throw new RuntimeException('The candidate was not scored.');
}

/**
 * A candidate that overlaps the fingerprint.
 *
 * @return WorkRecord The work.
 */
function scoringMatch(): WorkRecord
{
    return scoringWork('Journal of Metabolic Surgery', '2022-01-01', ['Christine Chapel', 'James Kirk', 'Ann Other'], ['Gastric Bypass', 'Weight Loss', 'Obesity']);
}

/**
 * A namesake's work that shares nothing with the fingerprint.
 *
 * @return WorkRecord The work.
 */
function scoringNamesake(): WorkRecord
{
    return new WorkRecord('Other', null, null, 'Dermatology Today', '1990-01-01', authors: [['name' => 'Lisa McCoy', 'affiliation' => 'Clinic of Skin']], meshTerms: ['Psoriasis']);
}

it('keys an author by surname and first initial, whatever the spelling', function (): void {
    // Expect the same key for a full given name and an initial
    expect(Fingerprint::authorKey('Christine Chapel'))->toBe('chapel c')
        ->and(Fingerprint::authorKey('C. Chapel'))->toBe('chapel c')
        ->and(Fingerprint::isSurname('Leonard M McCoy', 'mccoy'))->toBeTrue()
        ->and(Fingerprint::isSurname('Christine Chapel', 'mccoy'))->toBeFalse()
        ->and(Fingerprint::isSurname('Christine Chapel', ''))->toBeFalse();
});

it('builds the fingerprint from co-authors, terms, journals, affiliations and years, leaving the researcher out of the co-authors', function (): void {
    // Build it from the two confirmed works
    $fingerprint = scoringFingerprint();

    // Expect each part, with the researcher's own name absent from the co-authors
    expect(array_keys($fingerprint->coauthors))->toBe(['chapel c', 'kirk j'])
        ->and(array_keys($fingerprint->mesh))->toBe(['gastric bypass', 'weight loss'])
        ->and(array_keys($fingerprint->journals))->toBe(['journal of metabolic surgery'])
        ->and(array_keys($fingerprint->affiliations))->toBe(['department of surgery example university'])
        ->and($fingerprint->years)->toBe([2019, 2021])
        ->and($fingerprint->isEmpty())->toBeFalse()
        ->and((new Fingerprint)->isEmpty())->toBeTrue();
});

it('scores each signal of a matching candidate and of a namesake', function (): void {
    // Score both against the same fingerprint
    $match = ResearcherScorer::signals(scoringFingerprint(), 'mccoy', scoringMatch(), 1);
    $namesake = ResearcherScorer::signals(scoringFingerprint(), 'mccoy', scoringNamesake(), 1);

    // Expect the match to share two co-authors of three, two terms of three, the affiliation, the journal and the years
    expect($match['coauthors'])->toEqualWithDelta(2 / 3, 0.0001)
        ->and($match['mesh'])->toEqualWithDelta(2 / 3, 0.0001)
        ->and($match['affiliation'])->toBe(1.0)
        ->and($match['journal'])->toBe(1.0)
        ->and($match['temporal'])->toBe(0.9)
        ->and($match['agreement'])->toBe(0.0)
        ->and(array_sum($namesake))->toBe(0.0);
});

it('raises the score when more sources report the candidate', function (): void {
    // Score the same work reported by one source and by three
    $one = ResearcherScorer::signals(scoringFingerprint(), 'mccoy', scoringMatch(), 1)['agreement'];
    $three = ResearcherScorer::signals(scoringFingerprint(), 'mccoy', scoringMatch(), 3)['agreement'];

    // Expect agreement only from the second source on
    expect($one)->toBe(0.0)
        ->and($three)->toBe(1.0)
        ->and(scoringScorer(null)->raw(scoringMatch(), 3))->toBeGreaterThan(scoringScorer(null)->raw(scoringMatch(), 1));
});

it('puts a candidate in a band by its score', function (): void {
    // Expect the match to auto-approve at a threshold below its score and to queue above it
    expect(scoringScorer(0.5)->assess(scoringMatch(), 1)->band)->toBe(Band::AutoApprove)
        ->and(scoringScorer(0.95)->assess(scoringMatch(), 1)->band)->toBe(Band::Queue)
        ->and(scoringScorer(null)->assess(scoringMatch(), 1)->band)->toBe(Band::Queue)
        ->and(scoringScorer(0.5)->assess(scoringNamesake(), 1)->band)->toBe(Band::Discard)
        ->and(scoringScorer(0.5)->assess(scoringMatch(), 1)->score)->toBeGreaterThan(0.6);
});

it('never auto-approves a common surname, and scores it lower than a rare one', function (): void {
    // Compare a rare and a common surname on the same candidate
    $rare = scoringScorer(0.3)->assess(scoringMatch(), 1);
    $common = scoringScorer(0.3, 0.8)->assess(scoringMatch(), 1);

    // Expect the common one to score lower and go to the queue though it clears the threshold
    expect(scoringScore($common))->toBeLessThan(scoringScore($rare))
        ->and(scoringScore($common))->toBeGreaterThan(0.3)
        ->and($rare->band)->toBe(Band::AutoApprove)
        ->and($common->band)->toBe(Band::Queue);
});

it('skips scoring for a hard-identifier match', function (): void {
    // Expect a certain score for a work that scores nothing on the model
    expect(scoringScorer(null, 0.0, true)->assess(scoringNamesake(), 1))->toEqual(new Assessment(1.0, Band::Queue, [], true))
        ->and(scoringScorer(0.9, 0.9, true)->assess(scoringNamesake(), 1)->band)->toBe(Band::AutoApprove);
});

it('queues a candidate with no score when the researcher has no confirmed works', function (): void {
    // Score against an empty fingerprint
    $scorer = new ResearcherScorer(new Fingerprint, ResearcherScorer::PRIOR_WEIGHTS, Calibrator::identity(), 'mccoy', 0.0, 0.5, 0.1, false);

    // Expect no score and no discard
    expect($scorer->assess(scoringNamesake(), 1))->toEqual(new Assessment(null, Band::Queue));
});

it('calibrates a score to the share of confirmed candidates at that score', function (): void {
    // Fit twelve labeled scores where a pair at 0.3 and 0.4 breaks the order
    $samples = [];
    foreach ([0.1, 0.1, 0.2, 0.2, 0.3] as $raw) {
        $samples[] = ['raw' => $raw, 'confirmed' => false];
    }

    $samples[] = ['raw' => 0.35, 'confirmed' => true];
    $samples[] = ['raw' => 0.4, 'confirmed' => false];
    foreach ([0.6, 0.7, 0.8, 0.9, 0.95] as $raw) {
        $samples[] = ['raw' => $raw, 'confirmed' => true];
    }

    $calibrator = Calibrator::fit($samples);

    // Expect rejected-only scores to read 0, the pooled pair 0.5, and confirmed-only scores 1
    expect($calibrator->calibrate(0.1))->toBe(0.0)
        ->and($calibrator->calibrate(0.37))->toBe(0.5)
        ->and($calibrator->calibrate(0.7))->toBe(1.0)
        ->and($calibrator->calibrate(0.99))->toBe(1.0);
});

it('keeps the raw score without enough labeled history or without both labels', function (): void {
    // Expect the identity for too few samples and for a single label
    $few = Calibrator::fit([['raw' => 0.2, 'confirmed' => false], ['raw' => 0.9, 'confirmed' => true]]);
    $single = Calibrator::fit(array_map(static fn (int $index): array => ['raw' => $index / 20, 'confirmed' => true], range(1, 12)));

    expect($few->calibrate(0.42))->toBe(0.42)
        ->and($single->calibrate(0.42))->toBe(0.42)
        ->and(Calibrator::identity()->calibrate(0.7))->toBe(0.7);
});

it('breaks a score into signals that sum to the raw score, strongest first, each with a reason', function (): void {
    // Explain the matching candidate and read the raw score
    $scorer = scoringScorer(0.5, 0.4);
    $rows = $scorer->breakdown(scoringMatch(), 3);
    $contributions = array_column($rows, 'contribution');

    // Expect every signal once, in descending order, summing to the raw score within rounding
    expect(array_column($rows, 'signal'))->toHaveCount(6)
        ->and($contributions)->toBe(array_values(collect($contributions)->sortDesc()->all()))
        ->and(array_sum($contributions))->toEqualWithDelta($scorer->raw(scoringMatch(), 3), 0.001)
        ->and($rows[0]['signal'])->toBe('coauthors')
        ->and($rows[0]['label'])->toBe('Co-authors')
        ->and($rows[0]['reason'])->toBe('2 known co-authors appear.');
});

it('words the reason for each signal from what matched', function (): void {
    // Explain a match and a namesake
    $match = array_column(scoringScorer(0.5)->breakdown(scoringMatch(), 1), 'reason', 'signal');
    $namesake = array_column(scoringScorer(0.5)->breakdown(scoringNamesake(), 2), 'reason', 'signal');

    // Expect the reasons to name the counts and the misses
    expect($match['affiliation'])->toBe('The affiliation matches a known one.')
        ->and($match['mesh'])->toBe('2 known MeSH terms appear.')
        ->and($match['journal'])->toBe('A journal the researcher has published in.')
        ->and($match['temporal'])->toBe('1 year outside the years the researcher has published in.')
        ->and($match['agreement'])->toBe('Only one source reports it.')
        ->and($namesake['coauthors'])->toBe('No known co-authors appear.')
        ->and($namesake['affiliation'])->toBe('No known affiliation matches.')
        ->and($namesake['mesh'])->toBe('No known MeSH terms appear.')
        ->and($namesake['journal'])->toBe('Not a journal the researcher has published in.')
        ->and($namesake['temporal'])->toBe('29 years outside the years the researcher has published in.')
        ->and($namesake['agreement'])->toBe('2 sources report it.');
});

it('carries the breakdown on a scored assessment, and none on a hard-identifier match', function (): void {
    // Assess the same candidate with and without a hard identifier
    $scored = scoringScorer(0.5)->assess(scoringMatch(), 1);
    $anchored = scoringScorer(0.5, 0.0, true)->assess(scoringMatch(), 1);

    // Expect six signals for the first, and an anchored empty breakdown for the second
    expect($scored->breakdown)->toHaveCount(6)
        ->and($scored->anchored)->toBeFalse()
        ->and($scored->toArray()['band'])->toBe($scored->band->value)
        ->and($anchored->breakdown)->toBe([])
        ->and($anchored->anchored)->toBeTrue()
        ->and($anchored->toArray())->toBe(['band' => 'auto_approve', 'anchored' => true, 'signals' => []]);
});
