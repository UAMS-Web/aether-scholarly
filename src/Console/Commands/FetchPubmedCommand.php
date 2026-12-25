<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Scholarly\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use UAMSWeb\Aether\Scholarly\Publications\PublicationWriter;
use UAMSWeb\Aether\Scholarly\Sources\PubmedClient;

/**
 * Fetches publications from PubMed by each researcher's author string and
 * stores them as candidates.
 *
 * A name search matches every author who shares the string, so each result
 * enters the review queue as a candidate.
 */
#[Description('Fetch publications from PubMed for every researcher with a PubMed author string')]
#[Signature('scholarly:fetch-pubmed')]
final class FetchPubmedCommand extends FetchSourceCommand
{
    private PubmedClient $client;

    /**
     * Fetch and store the PubMed results of every researcher with an author string.
     *
     * @param  PubmedClient  $client  The PubMed client.
     * @param  PublicationWriter  $writer  The writer that stores each work.
     * @return int Failure when any researcher failed, otherwise success.
     */
    public function handle(PubmedClient $client, PublicationWriter $writer): int
    {
        // Say which rate limit applies, because the unauthenticated one makes a long run slow
        $this->client = $client;
        if (! $client->hasApiKey()) {
            $this->components->warn('No PubMed API key is configured (SCHOLARLY_PUBMED_API_KEY), so requests are limited to 3 a second.');
        }

        return $this->process($writer);
    }

    protected function source(): string
    {
        return 'pubmed';
    }

    protected function identifierField(): string
    {
        return 'pubmed_author_string';
    }

    protected function identifierLabel(): string
    {
        return 'a PubMed author string';
    }

    protected function fetch(string $identifier): array
    {
        return $this->client->search($identifier);
    }
}
