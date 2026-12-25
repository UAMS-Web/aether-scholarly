<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Scholarly\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use UAMSWeb\Aether\Scholarly\Publications\PublicationWriter;
use UAMSWeb\Aether\Scholarly\Sources\OrcidClient;

/**
 * Fetches each researcher's works from ORCID and stores them as candidates.
 */
#[Description('Fetch publications from ORCID for every researcher with an ORCID iD')]
#[Signature('scholarly:fetch-orcid')]
final class FetchOrcidCommand extends FetchSourceCommand
{
    private OrcidClient $client;

    /**
     * Fetch and store the works of every researcher with an ORCID iD.
     *
     * @param  OrcidClient  $client  The ORCID client.
     * @param  PublicationWriter  $writer  The writer that stores each work.
     * @return int Failure when any researcher failed, otherwise success.
     */
    public function handle(OrcidClient $client, PublicationWriter $writer): int
    {
        // Keep the client for the shared run, which asks for one researcher's works at a time
        $this->client = $client;

        return $this->process($writer);
    }

    protected function source(): string
    {
        return 'orcid';
    }

    protected function anchored(): bool
    {
        return true;
    }

    protected function identifierField(): string
    {
        return 'orcid_id';
    }

    protected function identifierLabel(): string
    {
        return 'an ORCID iD';
    }

    protected function fetch(string $identifier): array
    {
        return ['works' => $this->client->works($identifier), 'problems' => []];
    }
}
