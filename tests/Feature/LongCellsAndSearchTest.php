<?php

namespace Tests\Feature;

use App\Models\SheetTab;
use App\Models\Spreadsheet;
use App\Models\User;
use App\Services\StructureVersion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Found by running on MariaDB: a full cell of emoji did not fit, and Find failed on every sheet.
 */
class LongCellsAndSearchTest extends TestCase
{
    use RefreshDatabase;

    private Spreadsheet $sheet;

    private SheetTab $tab;

    protected function setUp(): void
    {
        parent::setUp();
        $owner = User::factory()->withPersonalTeam()->create();
        $this->sheet = Spreadsheet::create(['uuid' => (string) str()->uuid(), 'owner_id' => $owner->id, 'team_id' => $owner->currentTeam->id, 'name' => 'Long']);
        $this->tab = $this->sheet->sheetTabs()->firstOrFail();
        $this->actingAs($owner);
    }

    private function type(int $row, string $value): TestResponse
    {
        return $this->postJson("/spreadsheets/{$this->sheet->id}/tabs/{$this->tab->id}/cells", ['version' => StructureVersion::current($this->sheet->id), 'edits' => [['row' => $row, 'col' => 0, 'value' => $value]]]);
    }

    public function test_a_full_cell_of_emoji_is_kept_whole_and_so_is_its_history(): void
    {
        $long = str_repeat('😀', 32767);
        $this->type(0, $long)->assertOk();
        $this->assertTrue(DB::table('cells')->where('sheet_tab_id', $this->tab->id)->value('raw_value') === $long);

        $this->type(0, 'short')->assertOk();
        $this->assertTrue(DB::table('cell_history')->where('old_value', $long)->exists());
    }

    public function test_find_takes_signs_as_they_are_written(): void
    {
        foreach (['50% off', '50 off', 'a_b', 'axb', 'C:\new', 'Hey!'] as $row => $value) {
            $this->type($row, $value)->assertOk();
        }
        foreach (['50%' => 0, 'a_b' => 2, 'C:\n' => 4, 'y!' => 5] as $query => $row) {
            $this->getJson("/spreadsheets/{$this->sheet->id}/tabs/{$this->tab->id}/find?q=".urlencode($query))->assertOk()
                ->assertJsonCount(1, 'matches')->assertJsonPath('matches.0.r', $row);
        }
    }
}
