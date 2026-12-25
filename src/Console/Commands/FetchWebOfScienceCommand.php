<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Scholarly\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Support\Facades\Log;
use UAMSWeb\Aether\Scholarly\Publications\PublicationWriter;
use UAMSWeb\Aether\Scholarly\Sources\WebOfScienceClient;

/**
 * Fetches each researcher's works from Web of Science and stores them as candidates.
 *
 * The source is off while its API key is empty: the command says so once, writes
 * one log line, and succeeds without fetching, so the other sources still run.
 */
#[Description('Fetch publications from Web of Science for every researcher with a ResearcherID')]
#[Signature('scholarly:fetch-wos')]
final class FetchWebOfScienceCommand extends FetchSourceCommand
{
    private WebOfScienceClient $client;

    /**
     * Fetch and store the works of every researcher with a Web of Science ResearcherID.
     *
     * @param  WebOfScienceClient  $client  The Web of Science client.
     * @param  PublicationWriter  $writer  The writer that stores each work.
     * @return int Failure when any researcher failed, otherwise success.
     */
    public function handle(WebOfScienceClient $client, PublicationWriter $writer): int
    {
        // Skip the whole source, once, when it has no key
        if (! $client->configured()) {
            Log::info('Web of Science is not configured (WOS_API_KEY is empty), so scholarly:fetch-wos was skipped.');
            $this->components->warn('Web of Science is not configured (WOS_API_KEY is empty), so it was skipped.');

            return self::SUCCESS;
        }

        // Keep the client for the shared run, which asks for one researcher's works at a time
        $this->client = $client;

        return $this->process($writer);
    }

    protected function source(): string
    {
        return 'wos';
    }

    protected function anchored(): bool
    {
        return true;
    }

    protected function identifierField(): string
    {
        return 'wos_researcher_id';
    }

    protected function identifierLabel(): string
    {
        return 'a Web of Science ResearcherID';
    }

    protected function fetch(string $identifier): array
    {
        return $this->client->works($identifier);
    }
}
