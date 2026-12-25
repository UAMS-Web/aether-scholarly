<?php

declare(strict_types=1);

use UAMSWeb\Aether\Scholarly\Citations\CitationFormatter;

/**
 * The formatter prints a publication in AMA, APA and Vancouver style, and leaves out a part that is missing.
 *
 * @command  vendor/bin/pest tests/Unit/CitationFormatterTest.php
 */

/**
 * A publication with every part.
 *
 * @param  array<string, mixed>  $changes  Parts to replace.
 * @return array<string, mixed> The publication's data.
 */
function citedPublication(array $changes = []): array
{
    return $changes + [
        'title' => 'Gastric bypass and weight loss',
        'authors' => [['name' => 'Leonard M McCoy', 'affiliation' => null], ['name' => 'Christine Chapel', 'affiliation' => null]],
        'journal' => 'Journal of Metabolic Surgery',
        'publication_date' => '2020-05-01',
        'volume' => '12',
        'issue' => '3',
        'pages' => '201-209',
        'doi' => '10.1000/jms.2020.201',
    ];
}

/**
 * Authors named Author A, Author B and so on.
 *
 * @param  int  $count  How many authors.
 * @return list<array{name: string, affiliation: null}> The authors.
 */
function citedAuthors(int $count): array
{
    $authors = [];
    foreach (range(1, $count) as $number) {
        $authors[] = ['name' => 'Ann Surname'.$number, 'affiliation' => null];
    }

    return $authors;
}

it('formats the same publication in each of the three styles', function (string $style, string $expected): void {
    // Expect the known string for the style
    expect((new CitationFormatter)->format(citedPublication(), $style))->toBe($expected);
})->with([
    'ama' => ['ama', 'McCoy LM, Chapel C. Gastric bypass and weight loss. Journal of Metabolic Surgery. 2020;12(3):201-209. doi:10.1000/jms.2020.201'],
    'apa' => ['apa', 'McCoy, L. M., & Chapel, C. (2020). Gastric bypass and weight loss. Journal of Metabolic Surgery, 12(3), 201-209. https://doi.org/10.1000/jms.2020.201'],
    'vancouver' => ['vancouver', 'McCoy LM, Chapel C. Gastric bypass and weight loss. Journal of Metabolic Surgery. 2020;12(3):201-9. doi: 10.1000/jms.2020.201'],
    'upper case style' => ['APA', 'McCoy, L. M., & Chapel, C. (2020). Gastric bypass and weight loss. Journal of Metabolic Surgery, 12(3), 201-209. https://doi.org/10.1000/jms.2020.201'],
]);

it('limits the author list by style', function (): void {
    // Seven authors, 21 authors and one author
    $formatter = new CitationFormatter;

    // Expect AMA to keep three and Vancouver six of seven, APA to keep 19, an ellipsis and the last of 21
    expect($formatter->authors(citedAuthors(7), 'ama'))->toBe('Surname1 A, Surname2 A, Surname3 A, et al')
        ->and($formatter->authors(citedAuthors(7), 'vancouver'))->toBe('Surname1 A, Surname2 A, Surname3 A, Surname4 A, Surname5 A, Surname6 A, et al')
        ->and($formatter->authors(citedAuthors(21), 'apa'))->toStartWith('Surname1, A., Surname2, A.')
        ->and($formatter->authors(citedAuthors(21), 'apa'))->toContain('Surname19, A., . . . Surname21, A.')
        ->and($formatter->authors(citedAuthors(21), 'apa'))->not->toContain('Surname20')
        ->and($formatter->authors(citedAuthors(1), 'apa'))->toBe('Surname1, A.')
        ->and($formatter->authors(citedAuthors(7), 'apa'))->toContain('Surname6, A., & Surname7, A.');
});

it('reads initials from every given name, including hyphenated ones', function (): void {
    // One author with several given names
    $authors = [['name' => 'jean-paul Marie Cruz', 'affiliation' => null]];

    // Expect each given name to give an initial, the last word the surname
    expect((new CitationFormatter)->authors($authors, 'ama'))->toBe('Cruz JPM');
});

it('leaves out a part the publication lacks', function (): void {
    // A publication with only a title, and one with no volume or DOI
    $bare = ['title' => 'Only a title'];
    $partial = citedPublication(['volume' => null, 'issue' => null, 'doi' => null, 'pages' => null]);
    $formatter = new CitationFormatter;

    // Expect no stray punctuation, and the APA no-date marker
    expect($formatter->format($bare, 'ama'))->toBe('Only a title.')
        ->and($formatter->format($bare, 'apa'))->toBe('(n.d.). Only a title.')
        ->and($formatter->format($partial, 'ama'))->toBe('McCoy LM, Chapel C. Gastric bypass and weight loss. Journal of Metabolic Surgery. 2020.')
        ->and($formatter->format($partial, 'apa'))->toBe('McCoy, L. M., & Chapel, C. (2020). Gastric bypass and weight loss. Journal of Metabolic Surgery.');
});

it('does not double the full stop of a title that ends in one', function (): void {
    // A question title
    expect((new CitationFormatter)->format(citedPublication(['title' => 'Does it work?']), 'ama'))->toContain('Does it work? Journal');
});

it('abbreviates the last page of a range in Vancouver style only', function (string $pages, string $expected): void {
    // Expect the shortened last page
    expect((new CitationFormatter)->format(citedPublication(['pages' => $pages]), 'vancouver'))->toContain('12(3):'.$expected.'.');
})->with([
    'shared leading digits' => ['201-209', '201-9'],
    'three shared' => ['1201-1209', '1201-9'],
    'nothing shared' => ['98-105', '98-105'],
    'single page' => ['e123', 'e123'],
    'en dash' => ["195\u{2013}199", '195-9'],
]);

it('refuses a style it does not know', function (): void {
    // Expect the message to name the style
    expect(fn (): string => (new CitationFormatter)->format(citedPublication(), 'mla'))
        ->toThrow(InvalidArgumentException::class, 'The citation style must be ama, apa or vancouver, got mla.');
    expect(fn (): string => (new CitationFormatter)->authors([], 'mla'))
        ->toThrow(InvalidArgumentException::class);
});
