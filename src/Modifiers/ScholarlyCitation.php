<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Scholarly\Modifiers;

use InvalidArgumentException;
use Statamic\Entries\Entry as StoredEntry;
use Statamic\Modifiers\Modifier;
use UAMSWeb\Aether\Scholarly\Citations\CitationFormatter;

/**
 * `{{ publication | scholarly_citation:apa }}`
 *
 * Formats a publication, an entry or the array a template loops over, as a citation.
 * The parameter is `ama`, `apa` or `vancouver`, and defaults to `apa`. A value that
 * is not a publication, and a style that is none of the three, return the value
 * unchanged rather than breaking the page.
 */
final class ScholarlyCitation extends Modifier
{
    /**
     * The handle templates call the modifier by.
     *
     * @var string
     */
    protected static $handle = 'scholarly_citation';

    /**
     * Format a publication.
     *
     * @param  mixed  $value  A stored publication or its data.
     * @param  array<int, mixed>  $params  The modifier parameters; the first is the style.
     * @param  array<string, mixed>  $context  The template context.
     * @return mixed The citation, or the value when it cannot be formatted.
     */
    public function index(mixed $value, array $params, array $context): mixed
    {
        $data = $value instanceof StoredEntry ? CitationFormatter::dataOf($value) : $value;
        if (! is_array($data) || ! isset($data['title'])) {
            return $value;
        }

        $style = is_string($params[0] ?? null) ? $params[0] : CitationFormatter::APA;
        try {
            return (new CitationFormatter)->format($data, $style);
        } catch (InvalidArgumentException) {
            return $value;
        }
    }
}
