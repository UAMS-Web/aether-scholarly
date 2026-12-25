<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Scholarly\Fieldtypes;

use Statamic\Fields\Fieldtype;

/**
 * Shows why a publication scored as it did: the band, and each signal's contribution with a reason.
 *
 * The value is the breakdown the scorer stored with the publication. The field is a display of it, so
 * saving the publication in the Control Panel hands the same value back unchanged.
 */
final class ConfidenceFieldtype extends Fieldtype
{
    /**
     * The handle blueprints refer to the fieldtype by.
     *
     * @var string
     */
    protected static $handle = 'scholarly_confidence';

    /**
     * The title shown when picking a fieldtype.
     *
     * @var string
     */
    protected static $title = 'Scholarly confidence';

    /**
     * The group the fieldtype is listed under.
     *
     * @var list<string>
     */
    protected $categories = ['special'];

    /**
     * Whether the field can be localized, which a display of stored data cannot.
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
     * Send the stored breakdown to the Control Panel.
     *
     * @param  mixed  $data  The stored value.
     * @return mixed The value, or null when nothing is stored.
     */
    public function preProcess($data): mixed
    {
        return is_array($data) ? $data : null;
    }

    /**
     * Keep the stored breakdown as it is.
     *
     * @param  mixed  $data  The value the Control Panel sent back.
     * @return mixed The value, or null when it is not a breakdown.
     */
    public function process($data): mixed
    {
        return is_array($data) ? $data : null;
    }
}
