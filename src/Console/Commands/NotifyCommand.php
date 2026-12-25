<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Scholarly\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use UAMSWeb\Aether\Scholarly\Notifications\VerifierNotifier;

/**
 * Tells verifiers about candidate publications they have not heard of yet.
 *
 * In digest mode this is the daily send: schedule it once a day. Otherwise the fetch
 * and import commands run it themselves, and this command catches anything missed.
 */
#[Description('Notify verifiers of new candidate publications')]
#[Signature('scholarly:notify')]
final class NotifyCommand extends Command
{
    /**
     * Send the notices.
     *
     * @param  VerifierNotifier  $notifier  The notifier.
     * @return int Failure when any send failed, otherwise success.
     */
    public function handle(VerifierNotifier $notifier): int
    {
        $result = $notifier->sweep();
        $this->components->info(sprintf(
            'Covered %d candidates for %d verifiers. %d sends failed.',
            $result['candidates'],
            $result['verifiers'],
            $result['failures'],
        ));

        return $result['failures'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
