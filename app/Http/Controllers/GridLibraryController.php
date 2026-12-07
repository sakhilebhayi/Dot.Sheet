<?php

namespace App\Http\Controllers;

use App\Models\SheetTab;
use App\Models\Spreadsheet;
use App\Services\Integrations\FilesLibrary;
use App\Services\Integrations\FilesRefused;
use App\Services\ProtectionRefused;
use App\Services\SheetImports;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Import from the business's Dot.Files library (R-81): the editor lists the CSV and Excel files filed there and brings
 * one into the sheet. The same rules as an uploaded import apply, because it is the same import.
 */
class GridLibraryController extends Controller
{
    use AuthorizesRequests;

    public function index(Request $request, Spreadsheet $spreadsheet, FilesLibrary $library): JsonResponse
    {
        $this->authorize('update', $spreadsheet);
        abort_unless($library->available($spreadsheet, $request->user()), 404);

        $search = mb_substr(trim((string) $request->query('search')), 0, 100);
        $before = ctype_digit((string) $request->query('before')) ? (int) $request->query('before') : null;

        try {
            return response()->json($library->importable($spreadsheet, $request->user(), $search, $before));
        } catch (FilesRefused $refused) {
            return response()->json(['message' => $refused->getMessage()], $refused->status === 503 ? 503 : 422);
        }
    }

    public function import(Request $request, Spreadsheet $spreadsheet, FilesLibrary $library, SheetImports $imports): JsonResponse
    {
        $this->authorize('update', $spreadsheet);
        abort_unless($library->available($spreadsheet, $request->user()), 404);

        $validated = $request->validate([
            'document' => 'required|uuid',
            'sheet_tab_id' => 'nullable|integer',
        ]);

        $tab = SheetTab::where('spreadsheet_id', $spreadsheet->id)->find($validated['sheet_tab_id'] ?? 0) ?? $spreadsheet->defaultSheetTab();

        try {
            $fetched = $library->fetch($spreadsheet, $request->user(), $validated['document']);
        } catch (FilesRefused $refused) {
            return response()->json(['message' => $refused->getMessage()], $refused->status === 503 ? 503 : 422);
        }

        try {
            $result = $imports->into($spreadsheet, $tab, $fetched['file'], $request->user());
        } catch (ProtectionRefused $refused) {
            return response()->json(['message' => $refused->getMessage()], 422);
        } finally {
            @unlink((string) $fetched['file']->getRealPath());
        }

        if ($result['success'] ?? false) {
            $library->noteUse($spreadsheet, $request->user(), $validated['document']);
        }

        return response()->json($result + ['name' => $fetched['name']]);
    }
}
