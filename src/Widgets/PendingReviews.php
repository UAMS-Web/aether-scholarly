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
     * The widget's title.
     *
     * @var string
     */
    protected static $title = 'Publications awaiting review';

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

        $link = e(VerifierNotifier::reviewLink());

        return new HtmlString(sprintf(
            '<p>%d awaiting your review.</p><ul>%s</ul><p><a href="%s">Review publications</a></p>',
            $candidates->count(),
            $items,
            $link,
        ));
    }
}
