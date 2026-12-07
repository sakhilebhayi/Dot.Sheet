<?php

namespace App\Services;

use App\Models\Spreadsheet;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

/**
 * A new workbook from one file: every sheet with its formulas and formatting when the file is an Excel or ODS workbook
 * that fits, otherwise its first sheet as values. Shared by the upload on the home page and by "Open in Dot.Sheet"
 * from Dot.Files, so both start a workbook the same way.
 */
class WorkbookFromFile
{
    public const TOO_LARGE_NOTE = 'That file is too large to read whole, so its first sheet came in as values, without formulas or formatting.';

    public function __construct(private WorkbookImporter $importer) {}

    /**
     * @return array{spreadsheet: ?Spreadsheet, error: ?string, report: bool, note: ?string}
     */
    public function create(UploadedFile $file, User $user, ?int $teamId): array
    {
        $name = Str::limit(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME), 255, '') ?: 'Imported spreadsheet';
        $extension = strtolower($file->getClientOriginalExtension());
        $whole = in_array($extension, ['xlsx', 'xls', 'ods'], true);

        if ($whole) {
            try {
                if ($this->importer->fits($file->getRealPath(), $extension)) {
                    return ['spreadsheet' => $this->importer->import($file->getRealPath(), $extension, $name, $user, $teamId), 'error' => null, 'report' => true, 'note' => null];
                }
            } catch (ImportRefused $e) {
                return ['spreadsheet' => null, 'error' => $e->getMessage(), 'report' => false, 'note' => null];
            } catch (\Exception $e) {
                report($e);

                return ['spreadsheet' => null, 'error' => SpreadsheetImportExportService::UNREADABLE_MESSAGE, 'report' => false, 'note' => null];
            }
        }

        $spreadsheet = Spreadsheet::create([
            'uuid' => (string) Str::uuid(),
            'owner_id' => $user->id,
            'team_id' => $teamId,
            'name' => $name,
            'settings' => [],
        ]);

        $result = (new SpreadsheetImportExportService)->importFile($spreadsheet, $file, $spreadsheet->defaultSheetTab());

        if (! ($result['success'] ?? false)) {
            $spreadsheet->delete();

            return ['spreadsheet' => null, 'error' => $result['error'] ?? SpreadsheetImportExportService::UNREADABLE_MESSAGE, 'report' => false, 'note' => null];
        }

        return ['spreadsheet' => $spreadsheet, 'error' => null, 'report' => false, 'note' => $whole ? self::TOO_LARGE_NOTE : null];
    }
}
