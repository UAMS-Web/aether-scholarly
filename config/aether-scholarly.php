<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Add-on configuration
|--------------------------------------------------------------------------
|
| Statamic merges this file into the application's config under the add-on's
| handle (the package name without its vendor: `aether-scholarly`), so
| `config('aether-scholarly.some_key')` reads it. The host publishes it
| to its own `config/` directory with:
|
|     php artisan vendor:publish --tag=aether-scholarly-config
|
| Rename this file to `config/<handle>.php` when the package is renamed. Delete
| it, and the config test in `tests/Integration/ServiceProviderTest.php`, if the
| add-on has no settings.
|
| Give every setting a comment saying what it does and which values it takes,
| and a default that is safe to leave unset.
|
*/

return [

    // The handles of the collections whose entries are researchers, each with an
    // `orcid_id` field. `scholarly:fetch-orcid` reads every entry of each. Takes a
    // list of collection handles, such as ['people', 'researchers'].
    'researcher_collections' => ['people'],

    // The NCBI API key `scholarly:fetch-pubmed` sends. Without one PubMed allows 3
    // requests a second and the command says so; with one it allows 10. Takes a
    // string, or null for none. Read it from the environment, never commit it.
    'pubmed_api_key' => env('SCHOLARLY_PUBMED_API_KEY'),

    // The score below which a name-search candidate with no hard identifier is dropped
    // instead of queued. Takes a number from 0 to 1. A work matched by an ORCID iD is
    // never dropped.
    'discard_floor' => 0.1,

    // How common each surname is, in people per million, keyed by the lowercased
    // surname. A common surname lowers a candidate's score, and at 999 or more
    // (a commonness of 0.75) never auto-approves. Takes a map such as ['smith' => 10000].
    // A surname not listed counts as rare.
    'surname_prevalence' => [],

    // The Elsevier API key `scholarly:fetch-scopus` sends. It needs an institutional
    // Scopus subscription. Takes a string, or null for none, which turns the source
    // off: the command logs one line and fetches nothing. Read it from the
    // environment, never commit it.
    'scopus_api_key' => env('SCOPUS_API_KEY'),

    // The Clarivate API key `scholarly:fetch-wos` sends. It needs an institutional
    // Web of Science subscription. Takes a string, or null for none, which turns the
    // source off the same way.
    'wos_api_key' => env('WOS_API_KEY'),

];
