<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Scholarly\Notifications;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * The email that tells a verifier about candidate publications.
 */
final class CandidateNotice extends Mailable
{
    /**
     * @param  string  $noticeSubject  The subject line.
     * @param  string  $text  The body, as plain text with line breaks.
     */
    public function __construct(public readonly string $noticeSubject, public readonly string $text) {}

    /**
     * The message's subject.
     *
     * @return Envelope The envelope.
     */
    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->noticeSubject);
    }

    /**
     * The message's body.
     *
     * @return Content The content, with the text escaped and its line breaks kept.
     */
    public function content(): Content
    {
        return new Content(htmlString: nl2br(e($this->text)));
    }
}
