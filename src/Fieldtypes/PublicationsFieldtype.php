<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Scholarly\Fieldtypes;

use Statamic\Entries\Entry as StoredEntry;
use Statamic\Fields\Fieldtype;
use UAMSWeb\Aether\Scholarly\Notifications\VerifierNotifier;
use UAMSWeb\Aether\Scholarly\Publications\PublicationRepository;

/**
 * A read-only summary of a researcher's approved publications, for the researcher blueprint.
 *
 * It shows a count badge, the five most recent approved publications and a link to the
 * publications listing. It stores nothing: the value is always null.
 */
final class PublicationsFieldtype extends Fieldtype
{
    /**
     * How many recent publications the field lists.
     */
    public const int RECENT = 5;

    /**
     * The handle blueprints refer to the fieldtype by.
     *
     * @var string
     */
    protected static $handle = 'scholarly_publications';

    /**
     * The title shown when picking a fieldtype.
     *
     * @var string
     */
    protected static $title = 'Scholarly publications';

    /**
     * The group the fieldtype is listed under.
     *
     * @var list<string>
     */
    protected $categories = ['special'];

    /**
     * Whether the field can be localized, which a read-only summary cannot.
     *
     * @var bool
     */
    protected $localizable = false;

    /**
     * Whether the field is validated, which it never needs.
     *
     * @var bool
     */
    protected $validatable = false;

    /**
     * Whether the field can carry a default value.
     *
     * @var bool
     */
    protected $defaultable = false;

    /**
     * The data the Control Panel component shows, loaded with the entry.
     *
     * @return array{count: int, recent: list<array{title: string, journal: ?string, year: ?string}>, url: string} The count of approved publications, the most recent, and the listing address.
     */
    public function preload(): array
    {
        // A new entry has no id yet, so it has no publications
        $parent = $this->field()?->parent();
        $id = $parent instanceof StoredEntry ? $parent->id() : null;
        $publications = is_string($id) ? app(PublicationRepository::class)->approvedFor($id) : [];

        $recent = [];
        foreach (array_slice($publications, 0, self::RECENT) as $publication) {
            $title = $publication->get('title');
            $journal = $publication->get('journal');
            $date = $publication->get('publication_date');
            $recent[] = [
                'title' => is_string($title) ? $title : 'Untitled',
                'journal' => is_string($journal) ? $journal : null,
                'year' => is_string($date) && preg_match('/^\d{4}/', $date, $year) === 1 ? $year[0] : null,
            ];
        }

        return ['count' => count($publications), 'recent' => $recent, 'url' => VerifierNotifier::reviewLink()];
    }

    /**
     * Nothing is stored for the field.
     *
     * @param  mixed  $data  The submitted value.
     * @return null Always null.
     */
    public function process($data): mixed
    {
        return null;
    }

    /**
     * The field has no value to send to the Control Panel.
     *
     * @param  mixed  $data  The stored value.
     * @return null Always null.
     */
    public function preProcess($data): mixed
    {
        return null;
    }
}
