<?php

declare(strict_types=1);

use Illuminate\Validation\ValidationException;
use Statamic\Facades\Blueprint;
use Statamic\Facades\Fieldset;
use Statamic\Fields\Blueprint as FieldsBlueprint;
use Statamic\Fields\Field;
use Statamic\Fields\Fields;
use UAMSWeb\Aether\Scholarly\Publications\VerificationStatus;

/**
 * Read the publication blueprint the add-on offers.
 *
 * @return FieldsBlueprint The blueprint, or a failure when the add-on does not offer it.
 */
function publicationBlueprint(): FieldsBlueprint
{
    // Fail the test with a clear message rather than a null call
    return Blueprint::find('scholarly::publication') ?? throw new RuntimeException('The scholarly::publication blueprint is not registered.');
}

/**
 * Read the researcher fieldset's fields with a value set for the ORCID iD.
 *
 * @param  string  $orcid  The value to validate.
 * @return Fields The fields carrying the value.
 */
function researcherFieldsWith(string $orcid): Fields
{
    // Fail the test with a clear message rather than a null call
    $fieldset = Fieldset::find('scholarly::researcher') ?? throw new RuntimeException('The scholarly::researcher fieldset is not registered.');

    $filled = $fieldset->fields()->addValues(['orcid_id' => $orcid]);

    return $filled instanceof Fields ? $filled : throw new RuntimeException('The researcher fields did not accept the value.');
}

/**
 * The add-on offers the publication blueprint and a researcher fieldset to the
 * host under its own namespace.
 *
 * @command  vendor/bin/pest tests/Integration/PublicationBlueprintTest.php
 */
it('offers the publication blueprint with every Phase 1 field and its type', function (): void {
    // Read the blueprint the add-on offers
    $blueprint = publicationBlueprint();

    // Read each field's type by handle
    $types = [];
    foreach ($blueprint->fields()->all() as $handle => $field) {
        if ($field instanceof Field) {
            $types[$handle] = $field->type();
        }
    }

    // Expect the fields #1 lists for Phase 1, each with the type it names
    expect($types)->toBe([
        'title' => 'text',
        'mesh_terms' => 'taggable',
        'abstract' => 'textarea',
        'journal' => 'text',
        'volume' => 'text',
        'issue' => 'text',
        'pages' => 'text',
        'publication_date' => 'date',
        'authors' => 'grid',
        'pmid' => 'text',
        'doi' => 'text',
        'author_identifiers' => 'taggable',
        'external_urls' => 'grid',
        'researchers' => 'entries',
        'source_apis' => 'select',
        'confidence_score' => 'float',
        'confidence_breakdown' => 'scholarly_confidence',
        'verification_status' => 'select',
        'verified_by' => 'users',
        'notified_at' => 'date',
        'verified_at' => 'date',
    ]);
});

it('offers exactly the verification states and defaults to candidate', function (): void {
    // Read the status field from the blueprint
    $field = publicationBlueprint()->fields()->all()->get('verification_status');
    if (! $field instanceof Field) {
        throw new RuntimeException('The verification_status field is missing.');
    }

    // Expect its options to be the enum's cases and a new publication to start as a candidate
    $options = $field->config()['options'] ?? [];
    expect(is_array($options))->toBeTrue();
    expect(array_keys(is_array($options) ? $options : []))->toBe(array_map(static fn (VerificationStatus $status): string => $status->value, VerificationStatus::cases()))
        ->and($field->config()['default'] ?? null)->toBe(VerificationStatus::Candidate->value)
        ->and($field->config()['validate'] ?? null)->toBe(['required']);
});

it('accepts an ORCID iD of four groups of four digits, the last character a digit or X', function (string $orcid): void {
    // Validate the researcher fieldset with the iD
    $fields = researcherFieldsWith($orcid);

    // Expect the iD to pass its rule
    expect($fields->validate())->toHaveKey('orcid_id');
})->with(['digits' => '0000-0002-1825-0097', 'check character X' => '0000-0002-1694-233X']);

it('rejects a value that is not an ORCID iD', function (string $orcid): void {
    // Validate the researcher fieldset with the value
    $fields = researcherFieldsWith($orcid);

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
    $fieldset = Fieldset::find('scholarly::researcher') ?? throw new RuntimeException('The scholarly::researcher fieldset is not registered.');
    $handles = $fieldset->fields()->all()->keys()->all();

    // Expect the identifier, verifier, auto-approve threshold and last-fetched fields
    expect($handles)->toBe(['orcid_id', 'pubmed_author_string', 'scopus_author_id', 'wos_researcher_id', 'scholarly_verifier', 'scholarly_auto_approve_threshold', 'scholarly_publications', 'scholarly_last_fetched']);
});
