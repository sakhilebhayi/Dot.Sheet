<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Connected template library T5: the templates each person started a workbook from, for "Recently used" on the new
 * spreadsheet page. One row per person and template, moved forward on each use. A blueprint is named by its key
 * (kind "blueprint"), a team's template by its workbook id (kind "team"); a team template that is deleted or no longer
 * offered simply stops being shown, so no foreign key is needed for it. The table is prefixed because this database
 * may be shared with other Dot platforms.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sheet_template_uses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('kind', 12);
            $table->string('ref', 120);
            $table->timestamp('used_at');
            $table->unique(['user_id', 'kind', 'ref']);
            $table->index(['user_id', 'used_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sheet_template_uses');
    }
};
