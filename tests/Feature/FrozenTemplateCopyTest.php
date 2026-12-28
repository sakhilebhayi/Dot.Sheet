<?php

namespace Tests\Feature;

use App\Actions\Jetstream\DeleteUser;
use App\Models\Cell;
use App\Models\SheetTab;
use App\Models\Spreadsheet;
use App\Models\Team;
use App\Models\User;
use App\Services\CellWriter;
use App\Services\Integrations\AnalyticsSnapshot;
use App\Services\TemplateCopies;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\KnowsTheDatabase;
use Tests\TestCase;

/**
 * Connected template library T5, owner decision 2026-12-13: a team template is a frozen copy. Offering a workbook saves
 * a copy of it; new workbooks start from that copy; what people keep adding to the original reaches the team only when
 * someone who may manage its sharing updates the template. The copy is hidden everywhere.
 */
class FrozenTemplateCopyTest extends TestCase
{
    use KnowsTheDatabase;
    use RefreshDatabase;

    private User $owner;

    private Team $team;

    private User $editor;

    private Spreadsheet $workbook;

    protected function setUp(): void
    {
        parent::setUp();

        $this->owner = User::factory()->withPersonalTeam()->create();
        $this->team = $this->owner->currentTeam;
        $this->editor = User::factory()->withPersonalTeam()->create();
        $this->team->users()->attach($this->editor, ['role' => 'editor']);

        $this->workbook = Spreadsheet::create(['uuid' => (string) Str::uuid(), 'owner_id' => $this->owner->id, 'team_id' => $this->team->id, 'name' => 'Weekly fuel']);
        $this->write('A1', 'Truck');
    }

    private function tab(Spreadsheet $spreadsheet): SheetTab
    {
        return SheetTab::where('spreadsheet_id', $spreadsheet->id)->orderBy('sort_order')->firstOrFail();
    }

    private function write(string $where, string $value): void
    {
        [$col, $row] = [ord($where[0]) - 65, (int) substr($where, 1) - 1];
        app(CellWriter::class)->write($this->workbook->id, $this->tab($this->workbook)->id, [['row' => $row, 'col' => $col, 'value' => $value]], $this->owner->id);
    }

    private function offer(bool $on = true): void
    {
        $this->actingAs($this->owner)->postJson("/spreadsheets/{$this->workbook->id}/sharing/template", ['on' => $on])->assertOk();
    }

    /** @return list<string> */
    private function valuesIn(Spreadsheet $spreadsheet): array
    {
        return Cell::where('spreadsheet_id', $spreadsheet->id)->orderBy('row_index')->orderBy('col_index')->pluck('raw_value')->all();
    }

    private function startFromTemplate(User $user): Spreadsheet
    {
        $this->actingAs($user)->post('/spreadsheets/from-team-template', ['source' => $this->workbook->id])->assertRedirect();

        return Spreadsheet::where('owner_id', $user->id)->latest('id')->firstOrFail();
    }

    public function test_offering_saves_a_copy_and_new_workbooks_start_from_it_not_from_the_live_workbook(): void
    {
        $this->offer();
        $copy = app(TemplateCopies::class)->of($this->workbook);
        $this->assertNotNull($copy);
        $this->assertSame(['Truck'], $this->valuesIn($copy));

        // People keep working in the original, figures included.
        $this->write('A2', '1450 litres');

        $made = $this->startFromTemplate($this->editor);
        $this->assertSame(['Truck'], $this->valuesIn($made), 'the figures added since never reach the team\'s new workbooks');
        $this->assertSame('Weekly fuel', $made->name);
        $this->assertNull($made->frozen_from_id);
        $this->assertSame(['Truck', '1450 litres'], $this->valuesIn($this->workbook->fresh()), 'the original is left as it is');
    }

    public function test_updating_the_template_takes_in_what_the_workbook_holds_now(): void
    {
        $this->offer();
        $first = app(TemplateCopies::class)->of($this->workbook);
        $this->write('A2', 'Driver');

        $this->actingAs($this->owner)->postJson("/spreadsheets/{$this->workbook->id}/sharing/template/update")
            ->assertOk()->assertJsonPath('told', 'Template updated. New workbooks start from it as it is now.')
            ->assertJsonPath('template', true);

        $this->assertNull(Spreadsheet::withoutGlobalScope(Spreadsheet::ORIGINALS)->find($first->id), 'one copy at a time');
        $this->assertSame(['Truck', 'Driver'], $this->valuesIn($this->startFromTemplate($this->editor)));
    }

    public function test_only_someone_who_manages_sharing_may_update_it(): void
    {
        $this->offer();

        $this->actingAs($this->editor)->postJson("/spreadsheets/{$this->workbook->id}/sharing/template/update")->assertForbidden();
    }

    public function test_a_workbook_that_is_not_a_template_cannot_be_updated_as_one(): void
    {
        $this->actingAs($this->owner)->postJson("/spreadsheets/{$this->workbook->id}/sharing/template/update")
            ->assertStatus(422)->assertJsonPath('message', 'This is not offered as a template.');
        $this->assertNull(app(TemplateCopies::class)->of($this->workbook));
    }

    public function test_the_copy_is_hidden_from_lists_search_and_its_own_address(): void
    {
        $dashboardBefore = substr_count($this->actingAs($this->owner)->get('/dashboard')->assertOk()->getContent(), 'Weekly fuel');
        $this->offer();
        $copy = app(TemplateCopies::class)->of($this->workbook);

        $this->assertSame([$this->workbook->id], Spreadsheet::where('team_id', $this->team->id)->pluck('id')->all());
        $this->actingAs($this->owner)->get("/spreadsheets/{$copy->id}")->assertNotFound();
        $this->actingAs($this->owner)->getJson('/search?q=Weekly')->assertOk()->assertJsonCount(1, 'spreadsheets');
        $this->assertSame($dashboardBefore, substr_count($this->actingAs($this->owner)->get('/dashboard')->getContent(), 'Weekly fuel'));
        $this->actingAs($this->owner)->getJson('/search?q=Sheet1')->assertOk()->assertJsonCount(1, 'tabs');
        $this->assertSame(1, app(AnalyticsSnapshot::class)->metrics($this->team)['workbooks']);
    }

    public function test_the_migration_takes_a_copy_of_each_template_already_offered_and_skips_one_too_large(): void
    {
        if (! $this->onSqlite()) {
            $this->markTestSkipped('Changing a table ends the test\'s own transaction on MariaDB. The rehearsal undoes and makes every migration there.');
        }
        $migration = require database_path('migrations/2026_12_17_000002_keep_a_frozen_copy_of_each_team_template.php');
        $migration->down();

        $this->workbook->update(['is_template' => true]);
        $large = Spreadsheet::create(['uuid' => (string) Str::uuid(), 'owner_id' => $this->owner->id, 'team_id' => $this->team->id, 'name' => 'Big book', 'is_template' => true]);
        foreach (['A1', 'A2'] as $i => $where) {
            app(CellWriter::class)->write($large->id, $this->tab($large)->id, [['row' => $i, 'col' => 0, 'value' => $where]], $this->owner->id);
        }
        config(['sheet.duplicate_max_cells' => 1]);

        $migration->up();

        $copy = app(TemplateCopies::class)->of($this->workbook);
        $this->assertNotNull($copy);
        $this->assertSame(['Truck'], $this->valuesIn($copy));
        $this->assertSame($this->owner->id, $copy->owner_id);
        $this->assertNull(app(TemplateCopies::class)->of($large), 'too large: logged and left, the rest carry on');
        $this->assertSame(1, DB::table('spreadsheets')->whereNotNull('frozen_from_id')->count());
    }

    public function test_the_panel_says_when_the_copy_was_saved(): void
    {
        $this->offer();

        $this->actingAs($this->owner)->getJson("/spreadsheets/{$this->workbook->id}/sharing")
            ->assertOk()->assertJsonPath('template', true)
            ->assertJsonPath('template_taken', app(TemplateCopies::class)->takenAt($this->workbook)?->toIso8601String());

        $this->offer(false);
        $this->actingAs($this->owner)->getJson("/spreadsheets/{$this->workbook->id}/sharing")->assertJsonPath('template_taken', null);
    }

    public function test_taking_it_off_drops_the_copy(): void
    {
        $this->offer();
        $this->offer(false);

        $this->assertNull(app(TemplateCopies::class)->of($this->workbook));
        $this->assertSame(0, DB::table('spreadsheets')->whereNotNull('frozen_from_id')->count());
    }

    public function test_deleting_the_workbook_deletes_its_copy_and_the_copys_cells(): void
    {
        $this->offer();
        $copy = app(TemplateCopies::class)->of($this->workbook);

        $this->actingAs($this->owner)->delete("/spreadsheets/{$this->workbook->id}")->assertRedirect();

        $this->assertSame(0, DB::table('spreadsheets')->whereIn('id', [$this->workbook->id, $copy->id])->count());
        $this->assertSame(0, Cell::where('spreadsheet_id', $copy->id)->count());
    }

    public function test_moving_it_to_private_drops_the_copy_and_moving_it_to_another_team_retakes_it_there(): void
    {
        $this->offer();
        $other = Team::forceCreate(['user_id' => $this->owner->id, 'name' => 'Second site', 'personal_team' => false]);

        $this->actingAs($this->owner)->postJson("/spreadsheets/{$this->workbook->id}/sharing/place", ['team_id' => $other->id])->assertOk();
        $copy = app(TemplateCopies::class)->of($this->workbook->fresh());
        $this->assertSame($other->id, $copy?->team_id);
        $this->assertSame(1, DB::table('spreadsheets')->whereNotNull('frozen_from_id')->count());

        $this->actingAs($this->owner)->postJson("/spreadsheets/{$this->workbook->id}/sharing/place", ['team_id' => null])->assertOk();
        $this->assertFalse($this->workbook->fresh()->is_template);
        $this->assertSame(0, DB::table('spreadsheets')->whereNotNull('frozen_from_id')->count());
    }

    public function test_the_copy_belongs_to_the_team_owner_and_stays_when_the_person_who_offered_it_leaves(): void
    {
        $admin = User::factory()->withPersonalTeam()->create();
        $this->team->users()->attach($admin, ['role' => 'admin']);
        $this->workbook->update(['owner_id' => $admin->id]);
        $this->actingAs($admin)->postJson("/spreadsheets/{$this->workbook->id}/sharing/template", ['on' => true])->assertOk();

        $this->assertSame($this->owner->id, app(TemplateCopies::class)->of($this->workbook)?->owner_id);

        app(DeleteUser::class)->delete($admin);

        // The account's team workbooks pass to the team's owner, and the template keeps its copy.
        $this->assertSame($this->owner->id, $this->workbook->fresh()->owner_id);
        $this->assertSame(['Truck'], $this->valuesIn($this->startFromTemplate($this->editor)));
    }

    public function test_a_template_offered_before_copies_were_kept_gets_one_the_first_time_someone_starts_from_it(): void
    {
        $this->workbook->update(['is_template' => true]);
        $this->assertNull(app(TemplateCopies::class)->of($this->workbook));

        $made = $this->startFromTemplate($this->editor);

        $this->assertSame(['Truck'], $this->valuesIn($made));
        $this->assertNotNull(app(TemplateCopies::class)->of($this->workbook));
        $this->write('A2', 'later');
        $this->assertSame(['Truck'], $this->valuesIn($this->startFromTemplate($this->editor)));
    }

    public function test_a_workbook_too_large_to_copy_cannot_be_offered(): void
    {
        config(['sheet.duplicate_max_cells' => 1]);
        $this->write('A2', 'one too many');

        $this->actingAs($this->owner)->postJson("/spreadsheets/{$this->workbook->id}/sharing/template", ['on' => true])
            ->assertStatus(422)->assertJsonPath('message', fn (string $message) => str_contains($message, 'Make it smaller to offer it as a template.'));
        $this->assertFalse($this->workbook->fresh()->is_template);
    }
}
