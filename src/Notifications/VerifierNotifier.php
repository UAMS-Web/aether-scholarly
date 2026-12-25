<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Scholarly\Notifications;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Statamic\Entries\Entry as StoredEntry;
use Statamic\Facades\Entry;
use Statamic\Facades\User;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use UAMSWeb\Aether\Scholarly\Publications\PublicationRepository;
use UAMSWeb\Aether\Scholarly\Publications\ReviewQueue;
use UAMSWeb\Aether\Scholarly\Publications\VerificationStatus;

/**
 * Tells each researcher's verifier about new candidate publications.
 *
 * A candidate is new until it carries `notified_at`. Two channels send: email and a
 * webhook. The Control Panel channel is the dashboard widget, which lists what is
 * pending and needs nothing sent. Each channel is switched in `notifications.channels`,
 * and a channel that fails is logged without stopping the others. In digest mode
 * a verifier gets one email and one webhook call for everything new, instead of one per
 * candidate.
 */
final readonly class VerifierNotifier
{
    /**
     * @param  ReviewQueue  $queue  The review queue, for the pending count.
     */
    public function __construct(private ReviewQueue $queue) {}

    /**
     * Whether new candidates are sent as they appear, rather than in a daily digest.
     *
     * @return bool True when digest mode is off.
     */
    public function immediate(): bool
    {
        return config('aether-scholarly.notifications.digest') !== true;
    }

    /**
     * Send a notice about every candidate that has none yet.
     *
     * @return array{candidates: int, verifiers: int, failures: int} How many candidates were covered, how many verifiers heard, and how many sends failed.
     */
    public function sweep(): array
    {
        // Group the new candidates by the verifier of their researchers
        $groups = [];
        $covered = [];
        foreach (Entry::whereCollection(PublicationRepository::COLLECTION) as $publication) {
            if (! $publication instanceof StoredEntry
                || $publication->get('verification_status') !== VerificationStatus::Candidate->value
                || $publication->get('notified_at') !== null) {
                continue;
            }

            $verifiers = $this->verifiers($publication);
            foreach ($verifiers as $verifierId) {
                $groups[$verifierId][] = $publication;
            }

            if ($verifiers !== []) {
                $covered[] = $publication;
            }
        }

        // Send each verifier their notices
        $failures = 0;
        foreach ($groups as $verifierId => $publications) {
            $failures += $this->send((string) $verifierId, $publications);
        }

        // A candidate is notified once, whatever the channels did
        foreach ($covered as $publication) {
            $publication->set('notified_at', now()->format('Y-m-d H:i'));
            $publication->save();
        }

        return ['candidates' => count($covered), 'verifiers' => count($groups), 'failures' => $failures];
    }

    /**
     * The ids of the users who verify a publication's researchers.
     *
     * @param  StoredEntry  $publication  The publication.
     * @return list<string> The user ids.
     */
    private function verifiers(StoredEntry $publication): array
    {
        $ids = [];
        foreach (self::strings($publication->get('researchers')) as $researcherId) {
            $researcher = Entry::find($researcherId);
            if ($researcher instanceof StoredEntry) {
                array_push($ids, ...self::strings($researcher->get('scholarly_verifier')));
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Send one verifier their notices on every enabled channel.
     *
     * @param  string  $verifierId  The user id.
     * @param  list<StoredEntry>  $publications  The new candidates for this verifier.
     * @return int The number of sends that failed.
     */
    private function send(string $verifierId, array $publications): int
    {
        $user = User::find($verifierId);
        if ($user === null) {
            Log::warning("Scholarly notifications: the verifier {$verifierId} is not a user, so their candidates were not announced.");

            return 0;
        }

        $pending = $this->queue->candidatesFor($user)->count();
        $batches = $this->immediate() ? array_map(static fn (StoredEntry $publication): array => [$publication], $publications) : [$publications];
        $channels = config('aether-scholarly.notifications.channels');
        $channels = is_array($channels) ? $channels : [];

        $address = $user->email();
        $failures = 0;
        foreach ($batches as $batch) {
            $notice = $this->notice($batch, $pending);

            // Email
            if (($channels['mail'] ?? false) === true && is_string($address) && $address !== '') {
                $failures += $this->mail($address, $notice['subject'], $notice['text']);
            }

            // Webhook
            $url = config('aether-scholarly.notifications.webhook_url');
            if (($channels['webhook'] ?? false) === true && is_string($url) && $url !== '') {
                $failures += $this->webhook($url, $notice);
            }
        }

        return $failures;
    }

    /**
     * Describe a batch of candidates.
     *
     * @param  list<StoredEntry>  $batch  The candidates.
     * @param  int  $pending  How many candidates the verifier has pending in all.
     * @return array{subject: string, text: string, pending: int, link: string, candidates: list<array{title: string, journal: ?string, year: ?string, authors: string, score: ?float, researchers: list<string>}>} The notice.
     */
    private function notice(array $batch, int $pending): array
    {
        $candidates = [];
        $lines = [];
        $names = [];
        foreach ($batch as $publication) {
            $researchers = [];
            foreach (self::strings($publication->get('researchers')) as $researcherId) {
                $researcher = Entry::find($researcherId);
                $title = $researcher instanceof StoredEntry ? $researcher->get('title') : null;
                $researchers[] = is_string($title) ? $title : $researcherId;
            }

            $title = $publication->get('title');
            $journal = $publication->get('journal');
            $date = $publication->get('publication_date');
            $score = $publication->get('confidence_score');
            $candidate = [
                'title' => is_string($title) ? $title : 'Untitled',
                'journal' => is_string($journal) ? $journal : null,
                'year' => is_string($date) && preg_match('/^\d{4}/', $date, $year) === 1 ? $year[0] : null,
                'authors' => self::authors($publication->get('authors')),
                'score' => is_int($score) || is_float($score) ? (float) $score : null,
                'researchers' => $researchers,
            ];
            $candidates[] = $candidate;
            array_push($names, ...$researchers);
            $lines[] = sprintf(
                '- %s (%s, %s) by %s, score %s',
                $candidate['title'],
                $candidate['journal'] ?? 'no journal',
                $candidate['year'] ?? 'no year',
                $candidate['authors'] === '' ? 'unknown authors' : $candidate['authors'],
                $candidate['score'] === null ? 'none' : number_format($candidate['score'], 2),
            );
        }

        $link = self::reviewLink();
        $who = implode(', ', array_unique($names));
        $subject = sprintf('%d new publication%s to review for %s', count($batch), count($batch) === 1 ? '' : 's', $who);

        return [
            'subject' => $subject,
            'text' => sprintf("%s.\nPending for you in all: %d.\n\n%s\n\nReview them: %s", $subject, $pending, implode("\n", $lines), $link),
            'pending' => $pending,
            'link' => $link,
            'candidates' => $candidates,
        ];
    }

    /**
     * Send an email.
     *
     * @param  string  $address  The recipient.
     * @param  string  $subject  The subject.
     * @param  string  $text  The plain-text body.
     * @return int One when the send failed, otherwise zero.
     */
    private function mail(string $address, string $subject, string $text): int
    {
        try {
            Mail::to($address)->send(new CandidateNotice($subject, $text));
        } catch (TransportExceptionInterface $transportException) {
            Log::warning("Scholarly notifications: the email to {$address} failed: {$transportException->getMessage()}");

            return 1;
        }

        return 0;
    }

    /**
     * Post a notice to the webhook.
     *
     * @param  string  $url  The webhook address.
     * @param  array<string, mixed>  $notice  The notice, sent as JSON with `text` for Slack and Teams receivers.
     * @return int One when the call failed, otherwise zero.
     */
    private function webhook(string $url, array $notice): int
    {
        try {
            $response = Http::timeout(10)->post($url, $notice);
        } catch (ConnectionException $connectionException) {
            Log::warning("Scholarly notifications: the webhook could not be reached: {$connectionException->getMessage()}");

            return 1;
        }

        if ($response->failed()) {
            Log::warning("Scholarly notifications: the webhook answered {$response->status()}.");

            return 1;
        }

        return 0;
    }

    /**
     * The address of the review listing in the Control Panel.
     *
     * @return string The address.
     */
    public static function reviewLink(): string
    {
        $link = cp_route('collections.show', PublicationRepository::COLLECTION);

        return is_string($link) ? $link : '';
    }

    /**
     * Join an author list into names.
     *
     * @param  mixed  $authors  The stored authors.
     * @return string The names, comma separated.
     */
    private static function authors(mixed $authors): string
    {
        $names = [];
        foreach (is_array($authors) ? $authors : [] as $author) {
            $name = is_array($author) ? ($author['name'] ?? null) : null;
            if (is_string($name) && $name !== '') {
                $names[] = $name;
            }
        }

        return implode(', ', $names);
    }

    /**
     * Read a stored value as a list of strings.
     *
     * @param  mixed  $value  A single id or a list of ids.
     * @return list<string> The string items.
     */
    private static function strings(mixed $value): array
    {
        $items = is_array($value) ? $value : [$value];

        return array_values(array_filter($items, is_string(...)));
    }
}
