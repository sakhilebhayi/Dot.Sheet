<?php

namespace App\Support\Database;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * For migrations that undo an index. MariaDB and MySQL need an index behind every foreign key and quietly give up their own when a migration
 * makes a better one, so that better one cannot be dropped again until the foreign key has another. SQLite needs none.
 */
final class IndexDropper
{
    public static function dropKeepingForeignKeys(string $table, string $name): void
    {
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            $indexes = collect(Schema::getIndexes($table));
            $leading = $indexes->firstWhere('name', $name)['columns'][0] ?? null;
            $isForeignKey = collect(Schema::getForeignKeys($table))->contains(fn (array $key): bool => $key['columns'][0] === $leading);
            $hasAnother = $indexes->contains(fn (array $index): bool => $index['name'] !== $name && $index['columns'][0] === $leading);

            if ($isForeignKey && ! $hasAnother) {
                Schema::table($table, function (Blueprint $blueprint) use ($table, $leading): void {
                    $blueprint->index([$leading], "{$table}_{$leading}_foreign");
                });
            }
        }

        Schema::table($table, function (Blueprint $blueprint) use ($name): void {
            $blueprint->dropIndex($name);
        });
    }
}
