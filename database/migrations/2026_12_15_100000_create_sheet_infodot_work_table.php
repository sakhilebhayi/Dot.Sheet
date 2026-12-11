<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Actionable workflows W2 (work contract 0.4.2): a step of a business process in InfoDot that is done here as a
 * workbook. One row per InfoDot step; the source is unique, so the same step sent twice finds the workbook already made.
 * The table is prefixed because this database may be shared with other Dot platforms.
 *
 * Nothing is added to `spreadsheets`: a workbook is finished when someone marks it final or a keeper approves it, and
 * both are rows in `workbook_approvals`, which already keeps who and when.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sheet_infodot_work', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->constrained('teams')->cascadeOnDelete();
            $table->string('source', 120)->unique();
            // Null once the workbook is deleted: the row stays so the step reads as cancelled.
            $table->foreignId('spreadsheet_id')->nullable()->constrained('spreadsheets')->nullOnDelete();
            $table->string('link', 500)->nullable();
            $table->string('context', 255)->nullable();
            $table->timestamps();
            $table->index('spreadsheet_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sheet_infodot_work');
    }
};
