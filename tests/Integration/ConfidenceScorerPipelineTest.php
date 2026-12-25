<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Statamic\Entries\Collection as StoredCollection;
use Statamic\Entries\Entry as StoredEntry;
use Statamic\Facades\Entry;
use UAMSWeb\Aether\Scholarly\Publications\PublicationWriter;
use UAMSWeb\Aether\Scholarly\Publications\WorkRecord;
use UAMSWeb\Aether\Scholarly\Scoring\Assessment;
use UAMSWeb\Aether\Scholarly\Scoring\Band;
use UAMSWeb\Aether\Scholarly\Scoring\ResearcherScorer;
use UAMSWeb\Aether\Scholarly\Scoring\ScorerFactory;

/**
 * The scorer learns from the stored publications and decides what the writer stores.
 *
 * @command  vendor/bin/pest tests/Integration/ConfidenceScorerPipelineTest.php
 */

/**
 * Store an entry.
 *
 * @param  string  $collection  The collection handle.
 * @param  string  $id  The entry id, also its slug.
 * @param  array<string, mixed>  $data  The entry data.
 */
function pipelineEntry(string $collection, string $id, array $data): void
{
    // Build and save one step at a time, as the setters return untyped values
    $entry = new StoredEntry;
    $entry->collection($collection);
    $entry->id($id);
    $entry->slug($id);
    $entry->data($data);
    $entry->save();
}

/**
 * Store a publication of the researcher by McCoy with a verdict.
 *
 * @param  string  $id  The entry id.
 * @param  string  $status  The verification status.
 * @param  list<string>  $others  The other authors.
 * @param  string  $journal  The journal title.
 * @param  string  $date  The publication date.
 * @param  list<string>  $mesh  The MeSH terms.
 * @param  string  $byline  The researcher's name on the byline.
 */
function pipelinePublication(string $id, string $status, array $others, string $journal, string $date, array $mesh = [], string $byline = 'Leonard M McCoy'): void
{
    // Put the researcher first, with the affiliation the byline gives
    $authors = [['name' => $byline, 'affiliation' => 'Department of Surgery, Example University.']];
    foreach ($others as $name) {
        $authors[] = ['name' => $name, 'affiliation' => null];
    }

    pipelineEntry('publications', $id, [
        'title' => $id,
        'journal' => $journal,
        'publication_date' => $date,
        'authors' => $authors,
        'mesh_terms' => $mesh,
        'researchers' => ['leonard'],
        'source_apis' => ['orcid'],
        'verification_status' => $status,
    ]);
}

/**
 * Read the researcher entry.
 *
 * @return StoredEntry The entry.
 */
function pipelineResearcher(): StoredEntry
{
    $entry = Entry::find('leonard');

    return $entry instanceof StoredEntry ? $entry : throw new RuntimeException('The researcher was not stored.');
}

/**
 * Read a stored publication by its title.
 *
 * @param  string  $title  The title the work was stored with.
 * @return ?StoredEntry The publication, or null when none has the title.
 */
function pipelineByTitle(string $title): ?StoredEntry
{
    foreach (Entry::whereCollection('publications') as $publication) {
        if ($publication instanceof StoredEntry && $publication->get('title') === $title) {
            return $publication;
        }
    }

    return null;
}

/**
 * How many stored publications have a title.
 *
 * @param  string  $title  The title.
 * @return int The count.
 */
function pipelineTitleCount(string $title): int
{
    $count = 0;
    foreach (Entry::whereCollection('publications') as $publication) {
        $count += $publication instanceof StoredEntry && $publication->get('title') === $title ? 1 : 0;
    }

    return $count;
}

/**
 * The score of an assessment.
 *
 * @param  Assessment  $assessment  The assessment.
 * @return float The score.
 */
function pipelineScore(Assessment $assessment): float
{
    return $assessment->score ?? throw new RuntimeException('The candidate was not scored.');
}

/**
 * A candidate by McCoy.
 *
 * @param  string  $title  The title.
 * @param  string  $pmid  The PubMed id.
 * @param  list<string>  $others  The other authors.
 * @param  string  $journal  The journal title.
 * @param  string  $date  The publication date.
 * @param  list<string>  $mesh  The MeSH terms.
 * @return WorkRecord The work.
 */
function pipelineWork(string $title, string $pmid, array $others, string $journal, string $date = '2022-01-01', array $mesh = ['Gastric Bypass']): WorkRecord
{
    $authors = [['name' => 'Leonard M McCoy', 'affiliation' => 'Department of Surgery, Example University.']];
    foreach ($others as $name) {
        $authors[] = ['name' => $name, 'affiliation' => null];
    }

    return new WorkRecord($title, $pmid, null, $journal, $date, authors: $authors, meshTerms: $mesh);
}

/**
 * Seed the two confirmed works of a researcher.
 */
function pipelineSeedConfirmed(): void
{
    pipelinePublication('confirmed-a', 'approved', ['Christine Chapel', 'James Kirk'], 'Journal of Metabolic Surgery', '2019-01-01', ['Gastric Bypass']);
    pipelinePublication('confirmed-b', 'approved', ['Christine Chapel', 'James Kirk'], 'Journal of Metabolic Surgery', '2021-01-01', ['Gastric Bypass']);
}

/**
 * The writer.
 *
 * @return PublicationWriter The writer, built with its repository.
 */
function pipelineWriter(): PublicationWriter
{
    return app(PublicationWriter::class);
}

/**
 * Build a scorer for the researcher.
 *
 * @param  bool  $anchored  Whether a hard identifier matched.
 * @return ResearcherScorer The scorer.
 */
function pipelineScorer(bool $anchored = false): ResearcherScorer
{
    return app(ScorerFactory::class)->for(pipelineResearcher(), $anchored);
}

beforeEach(function (): void {
    // Create the collections and a researcher with a threshold
    foreach (['people', 'publications'] as $handle) {
        $collection = new StoredCollection;
        $collection->handle($handle);
        $collection->title(ucfirst($handle));
        $collection->save();
    }

    pipelineEntry('people', 'leonard', ['title' => 'Leonard McCoy', 'pubmed_author_string' => 'mccoy lm', 'scholarly_auto_approve_threshold' => 0.5]);
});

it('learns from the confirmed and rejected works, so a signal that does not separate them counts for nothing', function (): void {
    // Confirm two works with shared co-authors, and reject a namesake in the same journal with no shared co-author
    pipelineSeedConfirmed();
    pipelinePublication('namesake', 'rejected', ['Pat Other'], 'Journal of Metabolic Surgery', '2020-01-01', [], 'Lisa McCoy');
    config(['aether-scholarly.discard_floor' => 0.05]);

    // Score a candidate that shares only the journal
    $assessment = pipelineScorer()->assess(pipelineWork('Journal only', '1', ['Nobody Known'], 'Journal of Metabolic Surgery', '1990-01-01', []), 1);

    // Expect the journal to carry no weight now that the rejected namesake shares it, so the candidate is dropped
    expect($assessment->band)->toBe(Band::Discard);
});

it('keeps the prior weights when no work has been rejected', function (): void {
    // Confirm two works and score the same journal-only candidate
    pipelineSeedConfirmed();
    config(['aether-scholarly.discard_floor' => 0.05]);
    $assessment = pipelineScorer()->assess(pipelineWork('Journal only', '1', ['Nobody Known'], 'Journal of Metabolic Surgery', '1990-01-01'), 1);

    // Expect the prior weight of the journal to keep it in the queue
    expect($assessment->band)->toBe(Band::Queue)
        ->and(pipelineScore($assessment))->toBeGreaterThan(0.05);
});

it('reads the fingerprint from approved works only', function (): void {
    // Hold a candidate and a rejected work that share the candidate's journal, with no approved work
    pipelinePublication('held', 'candidate', ['Christine Chapel'], 'Journal of Metabolic Surgery', '2019-01-01');
    pipelinePublication('turned-down', 'rejected', ['Christine Chapel'], 'Journal of Metabolic Surgery', '2019-01-01');

    // Expect nothing to compare with, so a candidate is queued with no score
    expect(pipelineScorer()->assess(pipelineWork('New', '1', ['Christine Chapel'], 'Journal of Metabolic Surgery'), 1)->score)->toBeNull();
});

it('auto-approves a candidate at the threshold, recording the score, the time and the terms', function (): void {
    // Store a work that overlaps the confirmed works
    pipelineSeedConfirmed();
    $result = pipelineWriter()->store(pipelineWork('Match', '10', ['Christine Chapel', 'James Kirk'], 'Journal of Metabolic Surgery'), 'pubmed', 'leonard', pipelineScorer());
    $stored = pipelineByTitle('Match');

    // Expect an approved publication with a score at or above the threshold and no verifier
    expect($result)->toBe(PublicationWriter::CREATED)
        ->and($stored?->get('verification_status'))->toBe('approved')
        ->and($stored?->get('confidence_score'))->toBeGreaterThanOrEqual(0.5)
        ->and($stored?->get('verified_at'))->toBeString()
        ->and($stored?->get('verified_by'))->toBeNull()
        ->and($stored?->get('mesh_terms'))->toBe(['Gastric Bypass']);
});

it('queues a candidate between the floor and the threshold with its score', function (): void {
    // Store a work that shares only the journal and the years, with a threshold above its score
    pipelineSeedConfirmed();
    $researcher = pipelineResearcher();
    $researcher->set('scholarly_auto_approve_threshold', 0.95);
    $researcher->save();

    pipelineWriter()->store(pipelineWork('Middle', '11', ['Christine Chapel'], 'Journal of Metabolic Surgery'), 'pubmed', 'leonard', pipelineScorer());
    $stored = pipelineByTitle('Middle');

    // Expect a candidate holding its score
    expect($stored?->get('verification_status'))->toBe('candidate')
        ->and($stored?->get('confidence_score'))->toBeGreaterThan(0.1)
        ->and($stored?->get('verified_at'))->toBeNull();
});

it('discards a candidate below the floor without storing it', function (): void {
    // Store a namesake's work that shares nothing
    pipelineSeedConfirmed();
    $work = new WorkRecord('Namesake', '12', null, 'Dermatology Today', '1990-01-01', authors: [['name' => 'Lisa McCoy', 'affiliation' => 'Clinic of Skin']]);
    $result = pipelineWriter()->store($work, 'pubmed', 'leonard', pipelineScorer());

    // Expect the work dropped
    expect($result)->toBe(PublicationWriter::DISCARDED)
        ->and(pipelineByTitle('Namesake'))->toBeNull();
});

it('stores a hard-identifier match with a certain score and no discard', function (): void {
    // Store an unrelated work as an anchored source
    pipelineSeedConfirmed();
    $work = new WorkRecord('Anchored', '13', null, 'Dermatology Today', '1990-01-01');
    $result = pipelineWriter()->store($work, 'orcid', 'leonard', pipelineScorer(true));

    // Expect it approved at the threshold with the score 1
    expect($result)->toBe(PublicationWriter::CREATED)
        ->and(pipelineByTitle('Anchored')?->get('confidence_score'))->toBe(1.0)
        ->and(pipelineByTitle('Anchored')?->get('verification_status'))->toBe('approved');
});

it('never brings a rejected publication back when a later fetch finds it again', function (): void {
    // Store a candidate and reject it
    pipelineSeedConfirmed();
    $work = pipelineWork('Rejected later', '14', ['Christine Chapel'], 'Journal of Metabolic Surgery');
    pipelineWriter()->store($work, 'pubmed', 'leonard', pipelineScorer(false));
    $stored = pipelineByTitle('Rejected later');
    $stored?->set('verification_status', 'rejected');
    $stored?->save();

    // Find it again from the same source and from a second one, scored with a threshold it would pass
    $researcher = pipelineResearcher();
    $researcher->set('scholarly_auto_approve_threshold', 0.01);
    $researcher->save();

    $again = pipelineWriter()->store($work, 'pubmed', 'leonard', pipelineScorer());
    $second = pipelineWriter()->store($work, 'orcid', 'leonard', pipelineScorer());

    // Expect it rejected still, once
    expect($again)->toBe(PublicationWriter::UNCHANGED)
        ->and($second)->toBe(PublicationWriter::UPDATED)
        ->and(pipelineByTitle('Rejected later')?->get('verification_status'))->toBe('rejected')
        ->and(pipelineTitleCount('Rejected later'))->toBe(1);
});

it('raises the score when a second source reports a queued candidate, and approves it at the threshold', function (): void {
    // Queue a candidate with a threshold just above its single-source score
    pipelineSeedConfirmed();
    $work = pipelineWork('Two sources', '15', ['Christine Chapel'], 'Journal of Metabolic Surgery');
    $one = pipelineScorer()->assess($work, 1);
    $two = pipelineScorer()->assess($work, 2);
    $researcher = pipelineResearcher();
    $researcher->set('scholarly_auto_approve_threshold', (pipelineScore($one) + pipelineScore($two)) / 2);
    $researcher->save();

    pipelineWriter()->store($work, 'pubmed', 'leonard', pipelineScorer());
    $queued = pipelineByTitle('Two sources')?->get('verification_status');

    // Report it again from a second source
    pipelineWriter()->store($work, 'orcid', 'leonard', pipelineScorer());
    $stored = pipelineByTitle('Two sources');

    // Expect the second source to lift the score over the threshold
    expect(pipelineScore($two))->toBeGreaterThan(pipelineScore($one))
        ->and($queued)->toBe('candidate')
        ->and($stored?->get('verification_status'))->toBe('approved')
        ->and($stored?->get('confidence_score'))->toEqual($two->score);
});

it('enriches the next run with the co-authors of a candidate a verifier confirms', function (): void {
    // Score a candidate whose only shared signal is a new co-author, before and after that co-author's work is confirmed
    pipelineSeedConfirmed();
    $probe = pipelineWork('Probe', '16', ['Montgomery Scott'], 'Another Journal', '1990-01-01');
    $before = pipelineScore(pipelineScorer()->assess($probe, 1));
    pipelinePublication('confirmed-c', 'approved', ['Montgomery Scott'], 'Another Journal', '2020-01-01');
    $after = pipelineScore(pipelineScorer()->assess($probe, 1));

    // Expect the confirmed work to raise the score
    expect($after)->toBeGreaterThan($before);
});

it('drops and approves works through the fetch command by their scores', function (): void {
    // Seed a confirmed work that matches the first recorded PubMed result, and serve the recorded responses
    Sleep::fake();
    pipelinePublication('confirmed-a', 'approved', ['Christine Chapel'], 'Journal of Metabolic Surgery', '2019-01-01', ['Gastric Bypass', 'Weight Loss']);
    Http::fake(fn (Request $request) => match (true) {
        str_contains($request->url(), 'esearch.fcgi') => Http::response((string) file_get_contents(__DIR__.'/../Fixtures/pubmed/esearch.json')),
        default => Http::response((string) file_get_contents(__DIR__.'/../Fixtures/pubmed/efetch.xml')),
    });
    $exit = Artisan::call('scholarly:fetch-pubmed');
    $output = Artisan::output();

    // Expect one approved and scored result, and the two works that share nothing dropped
    $stored = pipelineByTitle('Gastric bypass and weight loss.');
    expect($exit)->toBe(0)
        ->and($output)->toContain('Created 1,')
        ->and($output)->toContain('2 discarded below the score floor')
        ->and($stored?->get('verification_status'))->toBe('approved')
        ->and($stored?->get('confidence_score'))->toBeGreaterThanOrEqual(0.5);
});

it('stores the breakdown with a scored candidate and a marker with a hard-identifier match', function (): void {
    // Store a scored candidate and an anchored one
    pipelineSeedConfirmed();
    pipelineWriter()->store(pipelineWork('Breakdown match', '30', ['Christine Chapel'], 'Journal of Metabolic Surgery'), 'pubmed', 'leonard', pipelineScorer(false));
    pipelineWriter()->store(new WorkRecord('Breakdown anchored', '31', null, 'Dermatology Today', '1990-01-01'), 'orcid', 'leonard', pipelineScorer(true));

    $scored = pipelineByTitle('Breakdown match')?->get('confidence_breakdown');
    $anchored = pipelineByTitle('Breakdown anchored')?->get('confidence_breakdown');
    if (! is_array($scored)) {
        throw new RuntimeException('The scored candidate has no breakdown.');
    }

    // Expect the signals for the first, and an anchored breakdown with none for the second
    expect($scored['band'] ?? null)->toBe('auto_approve')
        ->and($scored['anchored'] ?? null)->toBeFalse()
        ->and(is_countable($scored['signals'] ?? null) ? count($scored['signals']) : 0)->toBe(6)
        ->and($anchored)->toBe(['band' => 'auto_approve', 'anchored' => true, 'signals' => []]);
});

it('stores no breakdown when a candidate is stored without a scorer', function (): void {
    // Store a candidate with no scorer
    pipelineWriter()->store(pipelineWork('Breakdown without a scorer', '32', ['Christine Chapel'], 'Journal of Metabolic Surgery'), 'pubmed', 'leonard');

    // Expect no breakdown and no score
    expect(pipelineByTitle('Breakdown without a scorer')?->get('confidence_breakdown'))->toBeNull();
});
