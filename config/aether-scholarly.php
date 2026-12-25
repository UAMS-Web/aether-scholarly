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

];
