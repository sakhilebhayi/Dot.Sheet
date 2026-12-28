<?php

namespace App\Services\Integrations;

use App\Models\Spreadsheet;
use App\Models\Team;
use App\Models\User;
use Dot\Connect\Documents\Library;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Exceptions\DocumentRefused;
use Dot\Connect\Support\Connect;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The business's library in Dot.Files, as a workbook's editor uses it (R-81): pick a CSV or Excel file that is already
 * filed there and bring it into the sheet, with no download and upload in between. Dot.Files is asked in the person's
 * own name, so they see what they may see there and nothing else; this app keeps the document's reference, not a copy.
 *
 * Off unless Dot Connect is switched on, and only for a workbook that belongs to a business InfoDot knows.
 */
final class FilesLibrary
{
    /** What an import reads, among what Dot.Files keeps. */
    public const IMPORTABLE = ['csv', 'txt', 'xlsx', 'xls'];

    /** Same ceiling as an uploaded import. */
    public const MAX_BYTES = 10 * 1024 * 1024;

    public function available(Spreadsheet $spreadsheet, User $user): bool
    {
        $team = $spreadsheet->team;

        return Connect::enabled() && $team !== null && ! $team->personal_team
            && filled($team->infodot_team_uuid) && filled($user->infodot_user_uuid);
    }

    /**
     * Files in the library that an import can read, newest first.
     *
     * @return array{documents: list<array{uuid: string, name: string, size: int, updated_at: string|null}>, next_before: int|null}
     *
     * @throws FilesRefused
     */
    public function importable(Spreadsheet $spreadsheet, User $user, string $search = '', ?int $before = null): array
    {
        $found = $this->asking(fn () => $this->library($spreadsheet, $user)->search($search, 50, $before));

        $documents = [];
        foreach ($found['documents'] as $document) {
            if ($this->reads((string) ($document['name'] ?? ''), (int) ($document['size'] ?? 0))) {
                $documents[] = [
                    'uuid' => (string) $document['uuid'],
                    'name' => (string) $document['name'],
                    'size' => (int) $document['size'],
                    'updated_at' => isset($document['updated_at']) ? (string) $document['updated_at'] : null,
                ];
            }
        }

        return ['documents' => $documents, 'next_before' => $found['next_before']];
    }

    /**
     * The document's content as a file an import can read. The caller removes it when done (`@unlink($file->getRealPath())`).
     *
     * @return array{file: UploadedFile, name: string, version: int}
     *
     * @throws FilesRefused
     */
    public function fetch(Spreadsheet $spreadsheet, User $user, string $uuid): array
    {
        return $this->fetchFrom($this->library($spreadsheet, $user), $uuid);
    }

    /** A business has a library here for this person: Connect is on and both are known to InfoDot. */
    public function availableIn(?Team $team, User $user): bool
    {
        return Connect::enabled() && $team !== null && ! $team->personal_team
            && filled($team->infodot_team_uuid) && filled($user->infodot_user_uuid);
    }

    /**
     * One document's name and size, for the page that asks before a new workbook is started from it.
     *
     * @return array{uuid: string, name: string, size: int, readable: bool}
     *
     * @throws FilesRefused
     */
    public function describeIn(Team $team, User $user, string $uuid): array
    {
        $library = Library::for((string) $user->infodot_user_uuid, (string) $team->infodot_team_uuid);
        $document = $this->asking(fn () => $library->find($uuid));

        if ($document === null) {
            throw new FilesRefused('Dot.Files no longer has that document, or it is not yours to open.', 404);
        }

        $name = basename((string) ($document['name'] ?? ''));
        $size = (int) ($document['size'] ?? 0);

        return ['uuid' => $uuid, 'name' => $name, 'size' => $size, 'readable' => $this->reads($name, $size)];
    }

    /**
     * The same as fetch, for a document that is not yet in any workbook.
     *
     * @return array{file: UploadedFile, name: string, version: int}
     *
     * @throws FilesRefused
     */
    public function fetchIn(Team $team, User $user, string $uuid): array
    {
        return $this->fetchFrom(Library::for((string) $user->infodot_user_uuid, (string) $team->infodot_team_uuid), $uuid);
    }

    /**
     * @return array{file: UploadedFile, name: string, version: int}
     *
     * @throws FilesRefused
     */
    private function fetchFrom(Library $library, string $uuid): array
    {
        $document = $this->asking(fn () => $library->find($uuid));

        if ($document === null) {
            throw new FilesRefused('Dot.Files no longer has that document, or it is not yours to open.', 404);
        }

        $name = basename((string) ($document['name'] ?? ''));

        if (! $this->reads($name, (int) ($document['size'] ?? 0))) {
            throw new FilesRefused((int) ($document['size'] ?? 0) > self::MAX_BYTES ? 'That file is larger than 10 MB.' : 'Import a CSV or Excel file.', 422);
        }

        $content = $this->asking(fn () => $library->content($uuid));

        if (strlen($content['content']) > self::MAX_BYTES) {
            throw new FilesRefused('That file is larger than 10 MB.', 422);
        }

        $path = (string) tempnam(sys_get_temp_dir(), 'dotfiles-import-');
        file_put_contents($path, $content['content']);

        return ['file' => new UploadedFile($path, $name, null, null, true), 'name' => $name, 'version' => $content['version']];
    }

    /** Dot.Files shows the workbook under "Used in" on the document's page. Not worth failing an import over. */
    public function noteUse(Spreadsheet $spreadsheet, User $user, string $uuid): void
    {
        try {
            $this->library($spreadsheet, $user)->link($uuid, 'workbook', (string) $spreadsheet->uuid, (string) $spreadsheet->name, 'imported_into');
        } catch (ConnectUnavailable|DocumentRefused $e) {
            Log::notice('Dot.Files was not told a workbook uses a document.', ['spreadsheet_id' => $spreadsheet->id, 'reason' => $e->reason]);
        }
    }

    /**
     * The workbook is listed in the business's Dot.Files library, by name and where it opens here. Quietly: the
     * library is a convenience, and the workbook is none the worse without its entry.
     */
    public function list(Spreadsheet $spreadsheet, User $user): void
    {
        if (! $this->available($spreadsheet, $user)) {
            return;
        }

        try {
            $this->library($spreadsheet, $user)->registerPointer('workbook', (string) $spreadsheet->uuid, (string) $spreadsheet->name, '/spreadsheets/'.$spreadsheet->id);
        } catch (ConnectUnavailable|DocumentRefused $e) {
            Log::notice('A workbook was not listed in Dot.Files.', ['spreadsheet_id' => $spreadsheet->id, 'reason' => $e->reason]);
        }
    }

    /**
     * List the workbook once the response is out, and not again until its name changes or a day passes: opening a
     * workbook must never wait on, or fail because of, another platform. Answers whether it was put in hand.
     */
    public function listSoon(Spreadsheet $spreadsheet, User $user): bool
    {
        if (! $this->available($spreadsheet, $user)) {
            return false;
        }

        if (! Cache::add('dotfiles:listed:'.$spreadsheet->id.':'.md5($spreadsheet->name.'|'.$spreadsheet->team_id), 1, 86400)) {
            return false;
        }

        dispatch(fn () => $this->list($spreadsheet, $user))->afterResponse();

        return true;
    }

    /** The workbook is gone (or left the business), so its entry in the library goes too. */
    public function unlist(Spreadsheet $spreadsheet, User $user): void
    {
        if (! $this->available($spreadsheet, $user)) {
            return;
        }

        try {
            $this->library($spreadsheet, $user)->removePointer('workbook', (string) $spreadsheet->uuid);
        } catch (ConnectUnavailable|DocumentRefused $e) {
            Log::notice('A workbook was not taken off the Dot.Files list.', ['spreadsheet_id' => $spreadsheet->id, 'reason' => $e->reason]);
        }
    }

    private function reads(string $name, int $size): bool
    {
        return in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::IMPORTABLE, true) && $size <= self::MAX_BYTES;
    }

    private function library(Spreadsheet $spreadsheet, User $user): Library
    {
        return Library::for((string) $user->infodot_user_uuid, (string) $spreadsheet->team?->infodot_team_uuid);
    }

    /**
     * Ask Dot.Files, and put what went wrong into words the person can act on.
     *
     * @template T
     *
     * @param  callable(): T  $ask
     * @return T
     *
     * @throws FilesRefused
     */
    private function asking(callable $ask): mixed
    {
        try {
            return $ask();
        } catch (ConnectUnavailable) {
            throw new FilesRefused('Dot.Files cannot be reached right now. Try again in a moment.', 503);
        } catch (DocumentRefused $refused) {
            throw new FilesRefused(match ($refused->reason) {
                'not_found' => 'This business has no library in Dot.Files yet. Open Dot.Files once to start one.',
                'no_access' => 'Dot.Files does not have you in this business yet. Open Dot.Files once, then try again.',
                default => 'Dot.Files would not open the library. Try again in a moment.',
            }, $refused->status);
        }
    }
}
