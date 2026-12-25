<?php

declare(strict_types=1);

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Statamic\Auth\File\User as FileUser;
use Statamic\Entries\Collection as StoredCollection;
use Statamic\Entries\Entry as StoredEntry;
use Statamic\Facades\Entry;
use Statamic\Facades\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;
use UAMSWeb\Aether\Scholarly\Http\Controllers\ImportController;
use UAMSWeb\Aether\Scholarly\Import\PublicationImporter;
use UAMSWeb\Aether\Scholarly\Notifications\VerifierNotifier;

/**
 * The Control Panel upload imports a file exactly as `scholarly:import` does, for users who may edit publications.
 *
 * @command  vendor/bin/pest tests/Integration/ImportPageTest.php
 */

/**
 * Store an entry.
 *
 * @param  string  $collection  The collection handle.
 * @param  string  $id  The entry id, also its slug.
 * @param  array<string, mixed>  $data  The entry data.
 */
function importPageEntry(string $collection, string $id, array $data): void
{
    // Build and save one step at a time, as the setters return untyped values
    $entry = new StoredEntry;
    $entry->collection($collection);
    $entry->id($id);
    $entry->slug($id);
    $entry->data($data);
    $entry->save();
}

/**
 * Store a user and sign them in.
 *
 * @param  string  $id  The user id.
 * @param  string  $kind  `super`, `editor` (may edit publications) or `plain`.
 */
function importPageSignIn(string $id, string $kind): void
{
    // Build and save one step at a time, as the setters return untyped values
    $user = new FileUser;
    $user->id($id);
    $user->email($id.'@example.test');
    if ($kind === 'super') {
        $user->makeSuper();
    }

    $user->save();

    if ($kind === 'editor') {
        $role = Role::make('publication-editor');
        $role->addPermission('edit publications entries');
        $role->save();
        $user->assignRole('publication-editor');
        $user->save();
    }

    test()->actingAs($user);
}

/**
 * The path of a fixture.
 *
 * @param  string  $name  The file name under `tests/Fixtures/import`.
 * @return string The path.
 */
function importPageFixture(string $name): string
{
    return __DIR__.'/../Fixtures/import/'.$name;
}

/**
 * Post an upload to the page's endpoint.
 *
 * @param  string  $name  The name the browser sends, which decides the format.
 * @param  string  $contents  The file's text.
 * @param  mixed  $researcher  The researcher id.
 * @return JsonResponse The response.
 */
function importPageUpload(string $name, string $contents, mixed $researcher = 'leonard'): JsonResponse
{
    $request = Request::create('/', 'POST', ['researcher' => $researcher], [], ['file' => UploadedFile::fake()->createWithContent($name, $contents)]);

    return app(ImportController::class)->store($request, app(PublicationImporter::class), app(VerifierNotifier::class));
}

/**
 * The counts and problems an upload reported.
 *
 * @param  JsonResponse  $response  The response.
 * @return array{created: int, updated: int, unchanged: int, problems: list<string>} The report, with zeros and no problems when the body is not one.
 */
function importPageReport(JsonResponse $response): array
{
    $data = $response->getData(true);
    $data = is_array($data) ? $data : [];

    $problems = is_array($data['problems'] ?? null) ? array_values(array_filter($data['problems'], is_string(...))) : [];
    $count = static fn (string $key): int => is_int($data[$key] ?? null) ? $data[$key] : 0;

    return ['created' => $count('created'), 'updated' => $count('updated'), 'unchanged' => $count('unchanged'), 'problems' => $problems];
}

/**
 * The stored publication count.
 *
 * @return int The number of publication entries.
 */
function importPageStoredCount(): int
{
    return Entry::whereCollection('publications')->count();
}

/**
 * The message of a refusal.
 *
 * @param  JsonResponse  $response  The response.
 * @return string The message, or an empty string when there is none.
 */
function importPageMessage(JsonResponse $response): string
{
    $data = $response->getData(true);
    $message = is_array($data) ? ($data['message'] ?? '') : '';

    return is_string($message) ? $message : '';
}

beforeEach(function (): void {
    // The collections, and two researchers
    foreach (['people', 'publications'] as $handle) {
        $collection = new StoredCollection;
        $collection->handle($handle);
        $collection->title(ucfirst($handle));
        $collection->save();
    }

    importPageEntry('people', 'leonard', ['title' => 'Leonard McCoy']);
    importPageEntry('people', 'beverly', ['title' => 'Beverly Crusher']);
});

it('gives the upload the same counts, problems and candidates as the command for the same file', function (string $fixture, string $format): void {
    // Import the file through the upload as an editor
    importPageSignIn('eddie', 'editor');
    $contents = (string) file_get_contents(importPageFixture($fixture));
    $response = importPageUpload($fixture, $contents);
    $uploaded = importPageReport($response);
    $storedByUpload = importPageStoredCount();

    // Clear the publications, then run the command on the same file
    foreach (Entry::whereCollection('publications') as $publication) {
        if ($publication instanceof StoredEntry) {
            $publication->delete();
        }
    }

    Artisan::call('scholarly:import', ['file' => importPageFixture($fixture), '--researcher' => 'leonard']);
    $output = Artisan::output();

    // Expect the same counts and problems, in the command's own words, and the same number stored, all candidates
    expect($response->getStatusCode())->toBe(200)
        ->and($output)->toContain(sprintf('Created %d, updated %d, unchanged %d. %d could not be read.', $uploaded['created'], $uploaded['updated'], $uploaded['unchanged'], count($uploaded['problems'])))
        ->and($storedByUpload)->toBe(importPageStoredCount())
        ->and($storedByUpload)->toBe($uploaded['created'])
        ->and(array_filter($uploaded['problems'], static fn (string $problem): bool => str_contains($output, $problem)))->toBe($uploaded['problems']);
})->with([
    'BibTeX' => ['export.bib', 'bibtex'],
    'CSV' => ['export.csv', 'csv'],
]);

it('stores every upload as an unapproved candidate for the chosen researcher, and merges a repeat', function (): void {
    // Upload the same file twice as a super user, for a researcher
    importPageSignIn('root', 'super');
    $contents = (string) file_get_contents(importPageFixture('export.csv'));
    importPageUpload('export.csv', $contents);
    $again = importPageReport(importPageUpload('export.csv', $contents));
    $statuses = [];
    foreach (Entry::whereCollection('publications') as $publication) {
        $statuses[] = $publication instanceof StoredEntry ? [$publication->get('verification_status'), $publication->get('researchers')] : null;
    }

    // Expect two candidates linked to the researcher, and nothing created the second time
    expect($statuses)->toBe([['candidate', ['leonard']], ['candidate', ['leonard']]])
        ->and($again)->toMatchArray(['created' => 0, 'unchanged' => 2]);
});

it('refuses a user who may not edit publications, and imports nothing', function (): void {
    // Upload as a user with no permissions
    importPageSignIn('nobody', 'plain');
    $response = importPageUpload('export.csv', (string) file_get_contents(importPageFixture('export.csv')));

    // Expect a 403 and nothing stored
    expect($response->getStatusCode())->toBe(403)
        ->and(importPageMessage($response))->not->toBe('')
        ->and(importPageStoredCount())->toBe(0);
});

it('refuses an upload that cannot be used, with a message, and imports nothing', function (string $name, string $contents, mixed $researcher): void {
    // Upload something unusable as an editor
    importPageSignIn('eddie', 'editor');
    $response = importPageUpload($name, $contents, $researcher);

    // Expect a 422 with a message and nothing stored
    expect($response->getStatusCode())->toBe(422)
        ->and(importPageMessage($response))->not->toBe('')
        ->and(importPageStoredCount())->toBe(0);
})->with([
    'a file that is neither .bib nor .csv' => ['export.txt', 'title', 'leonard'],
    'a researcher that does not exist' => ['export.csv', "title\nx\n", 'missing'],
    'no researcher' => ['export.csv', "title\nx\n", null],
]);

it('refuses a file over the size limit', function (): void {
    // Upload a file one kilobyte over the limit
    importPageSignIn('eddie', 'editor');
    $request = Request::create('/', 'POST', ['researcher' => 'leonard'], [], ['file' => UploadedFile::fake()->create('big.csv', (ImportController::MAX_BYTES / 1024) + 1)]);
    $response = app(ImportController::class)->store($request, app(PublicationImporter::class), app(VerifierNotifier::class));

    // Expect a 422 naming the limit, and nothing stored
    expect($response->getStatusCode())->toBe(422)
        ->and(importPageMessage($response))->toContain('5 MB')
        ->and(importPageStoredCount())->toBe(0);
});

it('refuses a request with no file', function (): void {
    // Post only a researcher
    importPageSignIn('eddie', 'editor');
    $response = app(ImportController::class)->store(Request::create('/', 'POST', ['researcher' => 'leonard']), app(PublicationImporter::class), app(VerifierNotifier::class));

    // Expect a 422
    expect($response->getStatusCode())->toBe(422)->and(importPageMessage($response))->toContain('Choose');
});

it('shows the page to an editor with the researchers by name, and aborts for a user who may not import', function (): void {
    // Open the page as an editor
    importPageSignIn('eddie', 'editor');
    $request = Request::create('/');
    $request->headers->set('X-Inertia', 'true');

    $payload = json_decode((string) app(ImportController::class)->index()->toResponse($request)->getContent(), true);
    $props = is_array($payload) && is_array($payload['props'] ?? null) ? $payload['props'] : [];

    // Expect both researchers, sorted by title, and an upload address
    expect($props['researchers'] ?? null)->toBe([['id' => 'beverly', 'title' => 'Beverly Crusher'], ['id' => 'leonard', 'title' => 'Leonard McCoy']])
        ->and($props['uploadUrl'] ?? '')->toEndWith('/scholarly/import');

    // A user with no permission is refused
    importPageSignIn('nobody', 'plain');
    expect(fn () => app(ImportController::class)->index())->toThrow(HttpException::class);
});

it('names its routes and its permission', function (): void {
    // Expect the routes to resolve and the permission to be Statamic's own for the publications collection
    expect(cp_route('scholarly.import.index'))->toEndWith('/scholarly/import')
        ->and(cp_route('scholarly.import.store'))->toEndWith('/scholarly/import')
        ->and(ImportController::PERMISSION)->toBe('edit publications entries');
});
