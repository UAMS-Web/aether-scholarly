<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Scholarly\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Support\Facades\Log;
use UAMSWeb\Aether\Scholarly\Publications\PublicationWriter;
use UAMSWeb\Aether\Scholarly\Sources\ScopusClient;

/**
 * Fetches each researcher's works from Scopus and stores them as candidates.
 *
 * The source is off while its API key is empty: the command says so once, writes
 * one log line, and succeeds without fetching, so the other sources still run.
 */
#[Description('Fetch publications from Scopus for every researcher with a Scopus Author ID')]
#[Signature('scholarly:fetch-scopus')]
final class FetchScopusCommand extends FetchSourceCommand
{
    private ScopusClient $client;

    /**
     * Fetch and store the works of every researcher with a Scopus Author ID.
     *
     * @param  ScopusClient  $client  The Scopus client.
     * @param  PublicationWriter  $writer  The writer that stores each work.
     * @return int Failure when any researcher failed, otherwise success.
     */
    public function handle(ScopusClient $client, PublicationWriter $writer): int
    {
        // Skip the whole source, once, when it has no key
        if (! $client->configured()) {
            Log::info('Scopus is not configured (SCOPUS_API_KEY is empty), so scholarly:fetch-scopus was skipped.');
            $this->components->warn('Scopus is not configured (SCOPUS_API_KEY is empty), so it was skipped.');

            return self::SUCCESS;
        }

        // Keep the client for the shared run, which asks for one researcher's works at a time
        $this->client = $client;

        return $this->process($writer);
    }

    protected function source(): string
    {
        return 'scopus';
    }

    protected function anchored(): bool
    {
        return true;
    }

    protected function identifierField(): string
    {
        return 'scopus_author_id';
    }

    protected function identifierLabel(): string
    {
        return 'a Scopus Author ID';
    }

    protected function fetch(string $identifier): array
    {
        return $this->client->works($identifier);
    }
}
