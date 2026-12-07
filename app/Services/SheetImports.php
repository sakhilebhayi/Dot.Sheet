<?php

namespace App\Services;

use App\Models\Cell;
use App\Models\SheetTab;
use App\Models\Spreadsheet;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;

/**
 * A file brought into a sheet, wherever it came from (an upload, or the business's library in Dot.Files). The rules
 * are the same either way: protected cells refuse it, the sheet as it is now is copied first when it can be, and a
 * failed import leaves no copy behind.
 */
final class SheetImports
{
    /**
     * @return array<string, mixed> what the importer reports, plus `copied`: whether the sheet as it was is in Version history
     *
     * @throws ProtectionRefused
     */
    public function into(Spreadsheet $spreadsheet, ?SheetTab $tab, UploadedFile $file, User $user): array
    {
        if ($tab !== null) {
            app(SheetProtections::class)->refuseAny($spreadsheet, $tab->id, $user);
        }

        // An import writes over what is there, and nothing else can take it back.
        $copy = $tab !== null && SheetVersions::canCopyWhole($tab->id) && Cell::where('sheet_tab_id', $tab->id)->exists()
            ? app(SheetVersions::class)->snapshot($spreadsheet->id, $tab->id, (int) $user->id, SheetVersions::SAFETY, 'Before importing '.Str::limit($file->getClientOriginalName(), 80))
            : null;

        $importer = app(WorkbookImporter::class);
        $extension = strtolower($file->getClientOriginalExtension());
        try {
            $result = $tab !== null && in_array($extension, ['xlsx', 'xls', 'ods'], true) && $importer->fits($file->getRealPath(), $extension)
                ? $importer->intoSheet($file->getRealPath(), $extension, $spreadsheet, $tab)
                : (new SpreadsheetImportExportService)->importFile($spreadsheet, $file, $tab);
        } catch (ImportRefused $e) {
            $result = ['success' => false, 'error' => $e->getMessage()];
        } catch (\Exception $e) {
            report($e);
            $result = ['success' => false, 'error' => SpreadsheetImportExportService::UNREADABLE_MESSAGE];
        }

        if (! ($result['success'] ?? false)) {
            $copy?->delete();
            $copy = null;
        }

        return [...$result, 'copied' => $copy !== null];
    }
}
