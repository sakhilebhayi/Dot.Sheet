<?php

namespace Tests\Feature;

use App\Models\Cell;
use App\Models\Spreadsheet;
use App\Models\User;
use App\Services\StructureVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PDOException;
use Tests\TestCase;

/**
 * MariaDB ends one of two changes that hold what the other needs, and undoes all of it. Outside a transaction of the test's own, because that is
 * where a change can start again.
 */
class StartsAgainAfterAClashTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> tables that were empty before the test */
    private array $empty = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->empty = array_values(array_filter(Schema::getTableListing(schemaQualified: false), fn (string $table) => ! DB::table($table)->exists()));
        DB::commit();
    }

    protected function tearDown(): void
    {
        Schema::withoutForeignKeyConstraints(fn () => array_map(fn (string $table) => DB::table($table)->delete(), $this->empty));
        parent::tearDown();
    }

    public function test_inserting_a_row_starts_again_instead_of_saying_the_sheet_is_busy(): void
    {
        config(['sheet.structure_ops_enabled' => true]);
        $owner = User::factory()->withPersonalTeam()->create();
        $sheet = Spreadsheet::create(['uuid' => (string) Str::uuid(), 'owner_id' => $owner->id, 'team_id' => $owner->current_team_id ?? $owner->ownedTeams()->firstOrFail()->id, 'name' => 'Clash']);
        $tab = $sheet->sheetTabs()->firstOrFail();
        DB::table('cells')->insert(['spreadsheet_id' => $sheet->id, 'sheet_tab_id' => $tab->id, 'row_index' => 4, 'col_index' => 0, 'raw_value' => 'Kept', 'updated_at' => now()]);
        $clashes = 0;
        DB::listen(function ($query) use (&$clashes): void {
            if ($clashes < 2 && preg_match('/^update .cells. set .row_index./', $query->sql) === 1) {
                $clashes++;
                throw new PDOException('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock; try restarting transaction');
            }
        });

        $this->actingAs($owner)->postJson("/spreadsheets/{$sheet->id}/tabs/{$tab->id}/structure", [
            'version' => StructureVersion::current($sheet->id), 'action' => 'insert', 'axis' => 'row', 'at' => 2, 'count' => 1,
        ])->assertOk();

        $this->assertSame(2, $clashes);
        $this->assertSame([5], Cell::where('sheet_tab_id', $tab->id)->where('raw_value', 'Kept')->pluck('row_index')->map(fn ($r) => (int) $r)->all());
    }
}
