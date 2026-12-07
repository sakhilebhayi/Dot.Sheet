<?php

namespace App\Http\Controllers;

use App\Models\Team;
use App\Models\User;
use App\Services\Integrations\FilesLibrary;
use App\Services\Integrations\FilesRefused;
use App\Services\WorkbookFromFile;
use Dot\Connect\Support\Connect;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * "Open in Dot.Sheet" from Dot.Files (R-81 phase 3). Dot.Files sends the person here with the document's uuid and
 * nothing else. This page says what will happen and for which business; only the button starts a workbook, so a link
 * alone never creates anything. The document is then fetched from Dot.Files on the person's behalf, which is where
 * their own permission to open it is checked.
 *
 * Answers 404 unless Dot Connect is on.
 */
class OpenFromFilesController extends Controller
{
    public function show(Request $request, string $uuid, FilesLibrary $library): View
    {
        [$user, $team, $why] = $this->who($request, $uuid, $library);
        $document = null;

        if ($why === null) {
            try {
                $document = $library->describeIn($team, $user, $uuid);
                $why = $document['readable'] ? null : ($document['size'] > FilesLibrary::MAX_BYTES ? 'That file is larger than 10 MB, which is more than a workbook can start from.' : 'Dot.Sheet opens CSV and Excel files. This one is neither.');
            } catch (FilesRefused $refused) {
                $why = $refused->getMessage();
            }
        }

        return view('open-from-files', ['uuid' => $uuid, 'team' => $team, 'document' => $document, 'why' => $why]);
    }

    public function store(Request $request, string $uuid, FilesLibrary $library, WorkbookFromFile $workbooks): RedirectResponse
    {
        [$user, $team, $why] = $this->who($request, $uuid, $library);

        if ($why !== null) {
            return back()->with('error', $why);
        }

        // The page said which business the workbook is for. If the person has switched since, nothing is made.
        if (! hash_equals((string) $team->infodot_team_uuid, (string) $request->input('company'))) {
            return back()->with('error', 'You have switched business since this page was opened. Check the business below and try again.');
        }

        try {
            $fetched = $library->fetchIn($team, $user, $uuid);
        } catch (FilesRefused $refused) {
            return back()->with('error', $refused->getMessage());
        }

        try {
            $made = $workbooks->create($fetched['file'], $user, $team->id);
        } finally {
            @unlink((string) $fetched['file']->getRealPath());
        }

        if ($made['spreadsheet'] === null) {
            return back()->with('error', $made['error']);
        }

        $library->noteUse($made['spreadsheet'], $user, $uuid);

        return $made['report']
            ? redirect()->route('spreadsheets.show', $made['spreadsheet'])->with('import_report', true)
            : redirect()->route('spreadsheets.show', $made['spreadsheet'])->with('success', $made['note'] ?? 'Opened from Dot.Files as a new workbook. The file in Dot.Files is unchanged.');
    }

    /**
     * The person, the business the workbook would belong to, and why it cannot go ahead (null when it can).
     *
     * @return array{0: User, 1: ?Team, 2: ?string}
     */
    private function who(Request $request, string $uuid, FilesLibrary $library): array
    {
        abort_unless(Connect::enabled() && Str::isUuid($uuid), 404);

        /** @var User $user */
        $user = $request->user();
        /** @var Team|null $team */
        $team = $user->currentTeam;

        $why = match (true) {
            $team === null || $team->personal_team => 'Files in Dot.Files belong to a business. Switch to the business the file belongs to, then open it again from Dot.Files.',
            ! $library->availableIn($team, $user) => $team->name.' is not linked to its InfoDot company here yet. Open Dot.Sheet from InfoDot once, then try again.',
            ! $user->can('createSpreadsheet', $team) => 'You can read workbooks in '.$team->name.' but not add new ones. Ask an owner or an editor.',
            default => null,
        };

        return [$user, $team, $why];
    }
}
