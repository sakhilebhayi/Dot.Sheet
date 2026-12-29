<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A cell takes 32,767 characters. On SQLite `text` has no end; on MariaDB it ends at 64 KB, which is 16,000 emoji. SQLite is left alone.
 */
return new class extends Migration
{
    private const COLUMNS = [
        'cells' => ['raw_value', 'computed_value', 'formula'],
        'cell_history' => ['old_value', 'new_value'],
        'workflow_execution_logs' => ['actual_value'],
        'integration_deliveries' => ['payload'],
        'ai_prompts' => ['prompt'],
        'notifications' => ['data'],
    ];

    public function up(): void
    {
        $this->each('mediumText');
    }

    public function down(): void
    {
        $this->each('text');
    }

    private function each(string $type): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }
        foreach (self::COLUMNS as $table => $columns) {
            $required = collect(Schema::getColumns($table))->where('nullable', false)->pluck('name')->all();
            Schema::table($table, function (Blueprint $blueprint) use ($type, $columns, $required): void {
                foreach ($columns as $column) {
                    $blueprint->{$type}($column)->nullable(! in_array($column, $required, true))->change();
                }
            });
        }
    }
};
