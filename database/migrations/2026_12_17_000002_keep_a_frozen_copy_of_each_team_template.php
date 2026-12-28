<?php

use App\Models\Spreadsheet;
use App\Services\DuplicateRefused;
use App\Services\TemplateCopies;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Connected template library T5, owner decision 2026-12-13: a team template is a frozen copy, not the live workbook.
 *
 * A frozen copy is a workbook row that names the workbook it was taken from. The column has no foreign key on purpose:
 * adding one makes SQLite rebuild `spreadsheets`, and production is SQLite. Spreadsheet's deleting hook removes the
 * copy with its workbook, and a copy is owned by the team's owner, so deleting the team removes it too.
 *
 * Every workbook already offered as a template gets its copy now, as it is at deploy time. One that is too large to
 * copy is left without one and logged; starting from it is refused for the same reason, as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('spreadsheets', function (Blueprint $table) {
            $table->unsignedBigInteger('frozen_from_id')->nullable();
            $table->unique('frozen_from_id');
        });

        $copies = app(TemplateCopies::class);
        Spreadsheet::query()->where('is_template', true)->whereNotNull('team_id')->orderBy('id')->each(function (Spreadsheet $original) use ($copies) {
            try {
                DB::transaction(fn () => $copies->take($original));
            } catch (DuplicateRefused $refused) {
                Log::warning('T5: no template copy taken', ['spreadsheet_id' => $original->id, 'reason' => $refused->getMessage()]);
            }
        });
    }

    public function down(): void
    {
        DB::table('spreadsheets')->whereNotNull('frozen_from_id')->get(['id'])->each(function (object $row) {
            Spreadsheet::withoutGlobalScope(Spreadsheet::ORIGINALS)->whereKey($row->id)->first()?->delete();
        });

        Schema::table('spreadsheets', function (Blueprint $table) {
            $table->dropUnique(['frozen_from_id']);
            $table->dropColumn('frozen_from_id');
        });
    }
};
