<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Scholarly\Widgets;

use Illuminate\Support\HtmlString;
use Statamic\Contracts\Auth\User as UserContract;
use Statamic\Facades\User;
use Statamic\Widgets\Widget;
use UAMSWeb\Aether\Scholarly\Notifications\VerifierNotifier;
use UAMSWeb\Aether\Scholarly\Publications\ReviewQueue;

/**
 * The Control Panel channel of the verifier notifications.
 *
 * Lists the candidate publications the signed-in user may decide on, with a link to
 * the review listing. It is off when `notifications.channels.cp` is false.
 */
final class PendingReviews extends Widget
{
    /**
     * The widget's title, also shown as its heading.
     */
    private const string HEADING = 'Publications awaiting review';

    /**
     * The widget's title.
     *
     * @var string
     */
    protected static $title = self::HEADING;

    /**
     * The most candidates the widget lists.
     */
    private const int LIMIT = 10;

    /**
     * The widget's HTML.
     *
     * @return HtmlString The pending candidates, or an empty string when the channel is off.
     */
    public function html(): HtmlString
    {
        $channels = config('aether-scholarly.notifications.channels');
        $user = User::current();
        if (! is_array($channels) || ($channels['cp'] ?? false) !== true || ! $user instanceof UserContract) {
            return new HtmlString('');
        }

        // List the first few, newest storage order, under the total
        $candidates = app(ReviewQueue::class)->candidatesFor($user);
        $items = '';
        foreach ($candidates->take(self::LIMIT) as $publication) {
            $title = $publication->get('title');
            $items .= '<li>'.e(is_string($title) ? $title : 'Untitled').'</li>';
        }

        // Style inline with inherited colors, as the Control Panel's stylesheet only carries the classes it uses
        $list = $items === '' ? '' : '<ul style="list-style:disc;margin:0 0 .75rem;padding-left:1.25rem">'.$items.'</ul>';

        return new HtmlString(sprintf(
            '<div style="border:1px solid color-mix(in srgb,currentColor 20%%,transparent);border-radius:.5rem;padding:1rem">'
            .'<h2 style="font-size:1rem;font-weight:600;margin:0 0 .5rem">%s</h2>'
            .'<p style="margin:0 0 .5rem">%d awaiting your review.</p>%s'
            .'<p style="margin:0"><a href="%s" style="text-decoration:underline;text-underline-offset:2px">Review publications</a></p>'
            .'</div>',
            e(self::HEADING),
            $candidates->count(),
            $list,
            e(VerifierNotifier::reviewLink()),
        ));
    }
}
