<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Scholarly\Scopes;

use Statamic\Contracts\Auth\User as UserContract;
use Statamic\Facades\User;
use Statamic\Query\Scopes\Filter;
use Statamic\Stache\Query\EntryQueryBuilder;
use Statamic\Support\Arr;
use UAMSWeb\Aether\Scholarly\Publications\PublicationRepository;
use UAMSWeb\Aether\Scholarly\Publications\ReviewQueue;

/**
 * Narrows the publications listing to the candidates the signed-in user may decide on.
 */
final class AwaitingMyReview extends Filter
{
    public static function title(): string
    {
        return 'Awaiting my review';
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    protected function fieldItems(): array
    {
        return [
            'awaiting' => [
                'type' => 'toggle',
                'display' => 'Candidates I may approve or reject',
            ],
        ];
    }

    /**
     * Keep the candidates the signed-in user may decide on.
     *
     * @param  mixed  $query  The entry query.
     * @param  mixed  $values  The filter values.
     */
    public function apply($query, $values): void
    {
        // Without a signed-in user nothing is awaiting review
        $user = User::current();
        $ids = $user instanceof UserContract
            ? (new ReviewQueue)->candidatesFor($user)->map(static fn ($publication): mixed => $publication->id())->all()
            : [];

        if ($query instanceof EntryQueryBuilder) {
            $query->whereIn('id', $ids);
        }
    }

    public function badge(mixed $values): string
    {
        return 'Awaiting my review';
    }

    /**
     * Offer the filter on the publications listing only.
     *
     * @param  mixed  $key  The listing the filter is offered on.
     * @return bool True for the publications collection's entries.
     */
    public function visibleTo($key): bool
    {
        return $key === 'entries' && is_array($this->context) && Arr::get($this->context, 'collection') === PublicationRepository::COLLECTION;
    }
}
