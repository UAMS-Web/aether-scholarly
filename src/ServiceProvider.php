<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Scholarly;

use Illuminate\Console\Command;
use Statamic\Actions\Action;
use Statamic\CP\Navigation\Nav as NavManager;
use Statamic\Facades\Blueprint;
use Statamic\Facades\CP\Nav;
use Statamic\Facades\Fieldset;
use Statamic\Fields\Fieldtype;
use Statamic\Modifiers\Modifier;
use Statamic\Providers\AddonServiceProvider;
use Statamic\Query\Scopes\Filter;
use Statamic\Tags\Tags;
use Statamic\Widgets\Widget;
use UAMSWeb\Aether\Scholarly\Actions\ApprovePublications;
use UAMSWeb\Aether\Scholarly\Actions\RejectPublications;
use UAMSWeb\Aether\Scholarly\Console\Commands\FetchOrcidCommand;
use UAMSWeb\Aether\Scholarly\Console\Commands\FetchPubmedCommand;
use UAMSWeb\Aether\Scholarly\Console\Commands\FetchScopusCommand;
use UAMSWeb\Aether\Scholarly\Console\Commands\FetchWebOfScienceCommand;
use UAMSWeb\Aether\Scholarly\Console\Commands\ImportCommand;
use UAMSWeb\Aether\Scholarly\Console\Commands\InstallCommand;
use UAMSWeb\Aether\Scholarly\Console\Commands\NotifyCommand;
use UAMSWeb\Aether\Scholarly\Fieldtypes\ConfidenceFieldtype;
use UAMSWeb\Aether\Scholarly\Fieldtypes\PublicationsFieldtype;
use UAMSWeb\Aether\Scholarly\Http\Controllers\ImportController;
use UAMSWeb\Aether\Scholarly\Modifiers\ScholarlyCitation;
use UAMSWeb\Aether\Scholarly\Scopes\AwaitingMyReview;
use UAMSWeb\Aether\Scholarly\Sources\PubmedClient;
use UAMSWeb\Aether\Scholarly\Tags\Scholarly;
use UAMSWeb\Aether\Scholarly\Widgets\PendingReviews;

/**
 * Service provider for the add-on.
 *
 * The host application discovers it through `extra.laravel.providers` in
 * `composer.json`. Register the add-on's tags, fieldtypes, listeners, routes and
 * the like here, using the properties `AddonServiceProvider` documents, or in
 * `bootAddon()` for anything that needs Statamic booted first.
 */
class ServiceProvider extends AddonServiceProvider
{
    /**
     * The Vite build of the Control Panel assets. `input` and `publicDirectory`
     * must match `vite.config.js`; the built files are committed under
     * `resources/dist`.
     *
     * @var array{input: list<string>, publicDirectory: string}
     */
    // A property default holds no executable line, so coverage reports each item as uncovered
    // although tests/Unit/ViteBuildTest.php pins the whole array against vite.config.js.
    // The one marker below removes all four item mutants, for that one reason.
    // check-mutate-ignore-breadth reports a marker that removes more than one, so it is recorded
    // in tests/mutate-ignore-breadth.baseline.json; remove that entry when the marker goes.
    // @pest-mutate-ignore: RemoveArrayItem
    protected $vite = [
        'input' => [
            'resources/js/cp.js',
            'resources/css/cp.css',
        ],
        'publicDirectory' => 'resources/dist',
    ];

    /**
     * The Artisan commands the add-on registers.
     *
     * @var list<class-string<Command>>
     */
    protected $commands = [
        InstallCommand::class,
        FetchOrcidCommand::class,
        FetchPubmedCommand::class,
        FetchScopusCommand::class,
        FetchWebOfScienceCommand::class,
        ImportCommand::class,
        NotifyCommand::class,
    ];

    /**
     * The listing actions the add-on registers, which record a verifier's verdict.
     *
     * @var list<class-string<Action>>
     */
    protected $actions = [
        ApprovePublications::class,
        RejectPublications::class,
    ];

    /**
     * The listing filters the add-on registers.
     *
     * @var list<class-string<Filter>>
     */
    protected $scopes = [
        AwaitingMyReview::class,
    ];

    /**
     * The Control Panel routes the add-on registers.
     *
     * @var array{cp: string}
     */
    protected $routes = [
        'cp' => __DIR__.'/../routes/cp.php',
    ];

    /**
     * The dashboard widgets the add-on registers.
     *
     * @var list<class-string<Widget>>
     */
    protected $widgets = [
        PendingReviews::class,
    ];

    /**
     * The fieldtypes the add-on registers.
     *
     * @var list<class-string<Fieldtype>>
     */
    protected $fieldtypes = [
        ConfidenceFieldtype::class,
        PublicationsFieldtype::class,
    ];

    /**
     * The modifiers the add-on registers.
     *
     * @var list<class-string<Modifier>>
     */
    protected $modifiers = [
        ScholarlyCitation::class,
    ];

    /**
     * The tags the add-on registers.
     *
     * @var list<class-string<Tags>>
     */
    protected $tags = [
        Scholarly::class,
    ];

    /**
     * Boot the add-on once Statamic has booted.
     */
    public function bootAddon(): void
    {
        // Share one PubMed client, so its request spacing holds across every researcher in a run
        $this->app->singleton(PubmedClient::class);

        // Offer the publication blueprint to the host as `scholarly::publication`
        Blueprint::addNamespace('scholarly', __DIR__.'/../resources/blueprints');

        // Offer the researcher fields to the host as the `scholarly::researcher` fieldset
        Fieldset::addNamespace('scholarly', __DIR__.'/../resources/fieldsets');

        // Add the review page to the Control Panel navigation, for any user; the page lists only what they may decide on
        Nav::extend(function (NavManager $nav): void {
            // Set each property on its own statement, as the fluent getters return untyped values
            $item = $nav->create('Review publications');
            $item->section('Content');
            $item->route('scholarly.review.index');
            $item->icon('check-circle');

            // The import page is for users who may edit publications
            $import = $nav->create('Import publications');
            $import->section('Content');
            $import->route('scholarly.import.index');
            $import->icon('upload-cloud');
            $import->can(ImportController::PERMISSION);
        });
    }
}
