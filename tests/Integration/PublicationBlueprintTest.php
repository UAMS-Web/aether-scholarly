<?php

declare(strict_types=1);

use Illuminate\Validation\ValidationException;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Fieldset;
use UAMSWeb\Aether\Scholarly\Publications\VerificationStatus;

/**
 * The add-on offers the publication blueprint and a researcher fieldset to the
 * host under its own namespace.
 *
 * @command  vendor/bin/pest tests/Integration/PublicationBlueprintTest.php
 */
it('offers the publication blueprint with every Phase 1 field and its type', function (): void {
    // Read the blueprint the add-on offers
    $blueprint = Blueprint::find('scholarly::publication');
    expect($blueprint)->not->toBeNull();

    // Read each field's type by handle
    $types = $blueprint->fields()->all()->map(fn ($field): string => $field->type())->all();

    // Expect the fields #1 lists for Phase 1, each with the type it names
    expect($types)->toBe([
        'title' => 'text',
        'abstract' => 'textarea',
        'journal' => 'text',
        'volume' => 'text',
        'issue' => 'text',
        'pages' => 'text',
        'publication_date' => 'date',
        'authors' => 'grid',
        'pmid' => 'text',
        'doi' => 'text',
        'external_urls' => 'grid',
        'researchers' => 'entries',
        'source_apis' => 'select',
        'confidence_score' => 'float',
        'verification_status' => 'select',
        'verified_by' => 'users',
        'verified_at' => 'date',
    ]);
});

it('offers exactly the verification states and defaults to candidate', function (): void {
    // Read the status field from the blueprint
    $field = Blueprint::find('scholarly::publication')->field('verification_status');

    // Expect its options to be the enum's cases and a new publication to start as a candidate
    expect(array_keys($field->get('options')))->toBe(array_map(static fn (VerificationStatus $status): string => $status->value, VerificationStatus::cases()))
        ->and($field->get('default'))->toBe(VerificationStatus::Candidate->value)
        ->and($field->get('validate'))->toBe(['required']);
});

it('accepts an ORCID iD of four groups of four digits, the last character a digit or X', function (string $orcid): void {
    // Validate the researcher fieldset with the iD
    $fields = Fieldset::find('scholarly::researcher')->fields()->addValues(['orcid_id' => $orcid]);

    // Expect the iD to pass its rule
    expect($fields->validate())->toHaveKey('orcid_id');
})->with(['digits' => '0000-0002-1825-0097', 'check character X' => '0000-0002-1694-233X']);

it('rejects a value that is not an ORCID iD', function (string $orcid): void {
    // Validate the researcher fieldset with the value
    $fields = Fieldset::find('scholarly::researcher')->fields()->addValues(['orcid_id' => $orcid]);

    // Expect a validation error on the field
    expect(fn () => $fields->validate())->toThrow(ValidationException::class);
})->with([
    'three groups' => '0000-0002-1825',
    'letter in a group' => '0000-0002-18A5-0097',
    'lower-case check character' => '0000-0002-1694-233x',
    'no hyphens' => '0000000218250097',
    'trailing text' => '0000-0002-1825-0097 ',
]);

it('offers the researcher fields the later slices read', function (): void {
    // Read the handles of the researcher fieldset
    $handles = Fieldset::find('scholarly::researcher')->fields()->all()->keys()->all();

    // Expect the identifier, verifier and last-fetched fields
    expect($handles)->toBe(['orcid_id', 'pubmed_author_string', 'scholarly_verifier', 'scholarly_last_fetched']);
});
