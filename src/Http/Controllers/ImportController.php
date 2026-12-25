<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\Scholarly\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Inertia\Inertia;
use Inertia\Response;
use Statamic\Contracts\Auth\User as UserContract;
use Statamic\Entries\Entry as StoredEntry;
use Statamic\Facades\Entry;
use Statamic\Facades\User;
use Statamic\Http\Controllers\CP\CpController;
use UAMSWeb\Aether\Scholarly\Import\PublicationImporter;
use UAMSWeb\Aether\Scholarly\Notifications\VerifierNotifier;
use UAMSWeb\Aether\Scholarly\Publications\PublicationRepository;

/**
 * The Control Panel upload that imports a BibTeX or CSV file for a researcher.
 *
 * It calls the same `PublicationImporter::importFile()` as `scholarly:import`, so a file gives the same
 * candidates, merges and unreadable-entry report either way. Imported works are never approved. Only
 * users who may edit publications can open the page or upload.
 */
final class ImportController extends CpController
{
    /**
     * The permission that allows importing.
     */
    public const string PERMISSION = 'edit '.PublicationRepository::COLLECTION.' entries';

    /**
     * The largest file accepted, in bytes.
     */
    public const int MAX_BYTES = 5_242_880;

    /**
     * Show the upload page.
     *
     * @return Response The page, with the researchers to choose from.
     */
    public function index(): Response
    {
        abort_unless(self::allowed(), 403, 'You may not import publications.');

        $upload = cp_route('scholarly.import.store');

        return Inertia::render('scholarly::Import', [
            'researchers' => self::researchers(),
            'uploadUrl' => is_string($upload) ? $upload : '',
        ]);
    }

    /**
     * Import the uploaded file for the chosen researcher.
     *
     * @param  Request  $request  The request, with `file` and `researcher`.
     * @param  PublicationImporter  $importer  The importer the command also uses.
     * @param  VerifierNotifier  $notifier  Tells verifiers about the new candidates.
     * @return JsonResponse The counts and problems, with 403 when the user may not import and 422 for an unusable file or researcher.
     */
    public function store(Request $request, PublicationImporter $importer, VerifierNotifier $notifier): JsonResponse
    {
        // Refuse a user who may not edit publications
        if (! self::allowed()) {
            return response()->json(['message' => 'You may not import publications.'], 403);
        }

        // The works belong to one researcher, who must exist
        $id = $request->input('researcher');
        $researcher = is_string($id) && $id !== '' ? Entry::find($id) : null;
        if (! $researcher instanceof StoredEntry) {
            return response()->json(['message' => 'Choose an existing researcher.'], 422);
        }

        // Read the file, which must be a .bib or .csv within the size limit
        $file = $request->file('file');
        if (! $file instanceof UploadedFile || ! $file->isValid()) {
            return response()->json(['message' => 'Choose a .bib or .csv file to upload.'], 422);
        }

        if (PublicationImporter::formatOf($file->getClientOriginalName()) === null) {
            return response()->json(['message' => 'The file must end in .bib or .csv.'], 422);
        }

        if ($file->getSize() > self::MAX_BYTES) {
            return response()->json(['message' => 'The file is larger than '.(self::MAX_BYTES / 1_048_576).' MB.'], 422);
        }

        $contents = file_get_contents($file->getRealPath());
        if ($contents === false) {
            return response()->json(['message' => 'The file could not be read.'], 422);
        }

        // Import, then tell verifiers about the new candidates, unless a daily digest will
        $result = $importer->importFile($file->getClientOriginalName(), $contents, $id);
        if ($notifier->immediate()) {
            $notifier->sweep();
        }

        return response()->json($result);
    }

    /**
     * Whether the signed-in user may import.
     *
     * @return bool True for a user who may edit publication entries, which includes a super user.
     */
    public static function allowed(): bool
    {
        $user = User::current();

        return $user instanceof UserContract && ($user->isSuper() || $user->hasPermission(self::PERMISSION) === true);
    }

    /**
     * The researchers a file can be imported for.
     *
     * @return list<array{id: string, title: string}> The researcher entries of the configured collections.
     */
    private static function researchers(): array
    {
        $configured = config('aether-scholarly.researcher_collections', ['people']);
        $researchers = [];
        foreach (is_array($configured) ? $configured : [] as $handle) {
            foreach (is_string($handle) ? Entry::whereCollection($handle) : [] as $entry) {
                if (! $entry instanceof StoredEntry) {
                    continue;
                }

                $id = $entry->id();
                $title = $entry->get('title');
                if (is_string($id)) {
                    $researchers[] = ['id' => $id, 'title' => is_string($title) ? $title : $id];
                }
            }
        }

        usort($researchers, static fn (array $a, array $b): int => strcasecmp($a['title'], $b['title']));

        return $researchers;
    }
}
