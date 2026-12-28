<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SheetTab;
use App\Models\Spreadsheet;
use App\Services\Connect\SheetConnect;
use App\Services\SpreadsheetImportExportService;
use Dot\Connect\Http\Middleware\RequirePass;
use Dot\Connect\Jwt\Pass;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * A business's workbooks, read by another Dot platform for the person working in it (R-81 Phase 2c): Dot.Finance
 * lists them and reads one sheet as it stands, to import its rows. Each request needs a pass InfoDot issued in that
 * person's name with `documents.read`; they reach the workbooks they could open here and nothing else. Reading
 * changes nothing in the workbook.
 */
class ConnectWorkbookController extends Controller
{
    /** The most a platform reads in one go: the same ceiling Dot.Finance puts on an uploaded statement. */
    public const MAX_BYTES = 5 * 1024 * 1024;

    public function __construct(private SheetConnect $connect) {}

    public function index(Request $request): JsonResponse
    {
        $pass = RequirePass::pass($request);
        $workbooks = $this->connect->workbooks((string) $pass->companyUuid, $pass);

        if ($workbooks === null) {
            return $this->answer(['error' => 'no_access'], 403);
        }

        $search = mb_substr(trim((string) $request->query('search')), 0, 100);
        $limit = max(1, min(50, (int) $request->query('limit', 20)));

        return $this->answer([
            'company_uuid' => $pass->companyUuid,
            'workbooks' => SheetConnect::named($workbooks, $search)->with(['sheetTabs' => fn ($tabs) => $tabs->where('hidden', false)->select('id', 'spreadsheet_id', 'name', 'sort_order')])->orderByDesc('updated_at')->limit($limit)->get()
                ->map(fn (Spreadsheet $workbook) => [
                    'uuid' => (string) $workbook->uuid,
                    'name' => (string) $workbook->name,
                    'updated_at' => $workbook->updated_at?->toIso8601String(),
                    'sheets' => $workbook->sheetTabs->sortBy('sort_order')->values()->map(fn ($tab) => ['id' => (int) $tab->getKey(), 'name' => (string) $tab->getAttribute('name')])->all(),
                ])->all(),
        ]);
    }

    /** One sheet as CSV, values as they show (formulas worked out), with a checksum of exactly what was read. */
    public function csv(Request $request, string $uuid, int $sheet): Response
    {
        $pass = RequirePass::pass($request);
        $workbooks = $this->connect->workbooks((string) $pass->companyUuid, $pass);

        if ($workbooks === null) {
            return $this->answer(['error' => 'no_access'], 403);
        }

        $workbook = $workbooks->where('uuid', $uuid)->first();
        $tab = $workbook === null ? null : SheetTab::where('spreadsheet_id', $workbook->id)->find($sheet);

        if ($workbook === null || $tab === null) {
            return $this->answer(['error' => 'not_found'], 404);
        }

        $csv = (new SpreadsheetImportExportService)->exportCsv($workbook, $tab);

        if (strlen($csv) > self::MAX_BYTES) {
            return $this->answer(['error' => 'too_large'], 413);
        }

        Log::info('Dot Connect: a sheet was read for a person by another platform.', ['caller' => $pass->caller, 'spreadsheet_id' => $workbook->id, 'sheet_tab_id' => $tab->id]);

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store',
            'X-Content-Type-Options' => 'nosniff',
            'X-Dot-Document-Checksum' => hash('sha256', $csv),
            'X-Dot-Document-Name' => rawurlencode((string) $workbook->name),
            'X-Dot-Sheet-Name' => rawurlencode((string) $tab->name),
            'X-Dot-Document-Changed' => (string) $workbook->updated_at?->toIso8601String(),
        ]);
    }

    /** @param  array<string, mixed>  $body */
    private function answer(array $body, int $status = 200): JsonResponse
    {
        return response()->json($body, $status, ['Cache-Control' => 'no-store']);
    }
}
