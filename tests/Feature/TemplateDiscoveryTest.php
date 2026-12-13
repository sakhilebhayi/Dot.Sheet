<?php

namespace Tests\Feature;

use App\Models\Spreadsheet;
use App\Models\User;
use App\Services\TemplateCatalogue;
use App\Services\TemplatePreview;
use App\Services\TemplateUses;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Connected template library T5 in Dot.Sheet: a real preview of what a template makes, a finder over the list, and
 * the templates each person used last.
 */
class TemplateDiscoveryTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->withPersonalTeam()->create();
        $this->actingAs($this->owner);
    }

    private function teamTemplate(string $name, ?int $teamId = null): Spreadsheet
    {
        return Spreadsheet::create(['uuid' => (string) Str::uuid(), 'owner_id' => $this->owner->id, 'team_id' => $teamId ?? $this->owner->currentTeam->id, 'name' => $name, 'is_template' => true]);
    }

    public function test_the_preview_lays_out_each_sheet_from_the_blueprint_and_builds_nothing(): void
    {
        $workbooks = Spreadsheet::count();

        $this->get('/spreadsheets/templates/stock-register')
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertSee('Stock inventory register')
            ->assertSee('Unit cost')
            ->assertSee('=IF(OR(D2=&quot;&quot;,E2=&quot;&quot;),&quot;&quot;,D2*E2)', false)
            ->assertSee('0 or more')
            ->assertSee('Stock at a glance')
            ->assertSee('=SUM(Stock!G2:G301)')
            ->assertSee('300 rows ready for entries')
            ->assertSee('/spreadsheets/create?template=stock-register', false);

        $this->assertSame($workbooks, Spreadsheet::count(), 'a preview makes no workbook');
    }

    public function test_every_published_template_can_be_previewed(): void
    {
        foreach (array_keys(app(TemplateCatalogue::class)->published()) as $key) {
            $this->get("/spreadsheets/templates/{$key}")->assertOk();
        }
    }

    public function test_a_company_detail_shows_as_its_placeholder_in_the_preview(): void
    {
        $sheets = app(TemplatePreview::class)->sheets(['sheets' => [[
            'name' => 'Letterhead',
            'cells' => ['A1' => '{{ company_name }}', 'B2' => ['v' => '=SUM(C1:C3)']],
            'allowed' => ['D4:D9' => ['Yes', 'No']],
        ]]]);

        $this->assertSame(['text' => '[Company name]', 'kind' => 'text'], $sheets[0]['rows'][0]['cells'][0]);
        $this->assertSame(['text' => '=SUM(C1:C3)', 'kind' => 'formula'], $sheets[0]['rows'][1]['cells'][1]);
        $this->assertSame(['text' => 'Yes, No', 'kind' => 'allowed'], $sheets[0]['rows'][3]['cells'][3]);
        $this->assertSame(['A', 'B', 'C', 'D'], $sheets[0]['letters']);
    }

    public function test_a_wide_or_long_sheet_says_how_much_more_the_workbook_holds(): void
    {
        $columns = array_map(fn (int $n) => ['heading' => "Column {$n}"], range(1, 15));
        $sheet = app(TemplatePreview::class)->sheets(['sheets' => [['name' => 'Wide', 'table' => ['rows' => 50, 'columns' => $columns], 'cells' => ['A30' => 'Total']]]])[0];

        $this->assertCount(TemplatePreview::MAX_COLUMNS, $sheet['letters']);
        $this->assertSame(3, $sheet['more_columns']);
        $this->assertCount(TemplatePreview::MAX_ROWS, $sheet['rows']);
        $this->assertSame(6, $sheet['more_rows']);
    }

    public function test_an_unknown_or_unpublished_template_is_not_found(): void
    {
        $this->get('/spreadsheets/templates/no-such-template')->assertNotFound();
        $this->get('/spreadsheets/templates/Stock_Register')->assertNotFound();

        $this->app->instance(TemplateCatalogue::class, new class extends TemplateCatalogue
        {
            public function published(): array
            {
                return array_diff_key(parent::published(), ['stock-register' => true]);
            }
        });
        $this->get('/spreadsheets/templates/stock-register')->assertNotFound();
    }

    public function test_the_preview_needs_a_signed_in_person(): void
    {
        auth()->logout();

        $this->get('/spreadsheets/templates/stock-register')->assertRedirect();
    }

    public function test_the_list_carries_a_preview_link_and_the_words_the_finder_reads(): void
    {
        $this->get('/spreadsheets/create')
            ->assertOk()
            ->assertSee('id="template-find"', false)
            ->assertSee('aria-label="Preview: Stock inventory register"', false)
            ->assertSee(route('spreadsheets.template-preview', 'stock-register'), false)
            ->assertSee('data-find="stock inventory register what you hold', false);
    }

    public function test_recently_used_shows_the_last_templates_newest_first(): void
    {
        Carbon::setTestNow('2026-12-17 09:00');
        $this->post('/spreadsheets/from-template', ['template' => 'leave-tracker'])->assertRedirect();
        Carbon::setTestNow('2026-12-17 10:00');
        $this->post('/spreadsheets/from-template', ['template' => 'stock-register'])->assertRedirect();
        Carbon::setTestNow('2026-12-17 11:00');
        $this->post('/spreadsheets/from-template', ['template' => 'leave-tracker'])->assertRedirect();
        Carbon::setTestNow();

        $this->assertSame(2, DB::table('sheet_template_uses')->where('user_id', $this->owner->id)->count(), 'one row per template, moved forward');
        $recent = app(TemplateUses::class)->recent($this->owner);
        $this->assertSame(['leave-tracker', 'stock-register'], array_map(fn (array $use) => $use['blueprint']['key'], $recent));

        $this->get('/spreadsheets/create')->assertSeeInOrder(['Recently used', 'Leave tracker', 'Stock inventory register', 'Start from an idea'], false);
    }

    public function test_recently_used_is_per_person_and_shows_at_most_four(): void
    {
        foreach (['leave-tracker', 'stock-register', 'cash-flow', 'task-tracker', 'risk-register'] as $key) {
            app(TemplateUses::class)->record($this->owner, TemplateUses::BLUEPRINT, $key);
        }

        $this->assertCount(TemplateUses::SHOWN, app(TemplateUses::class)->recent($this->owner));

        $someoneElse = User::factory()->withPersonalTeam()->create();
        $this->assertSame([], app(TemplateUses::class)->recent($someoneElse));
        $this->actingAs($someoneElse)->get('/spreadsheets/create')->assertDontSee('Recently used');
    }

    public function test_a_team_template_is_remembered_and_dropped_once_it_is_no_longer_offered_to_you(): void
    {
        $template = $this->teamTemplate('Weekly fuel');

        $this->post('/spreadsheets/from-team-template', ['source' => $template->id])->assertRedirect();
        $recent = app(TemplateUses::class)->recent($this->owner);
        $this->assertSame($template->id, $recent[0]['workbook']?->id);
        $this->get('/spreadsheets/create')->assertSee('Recently used')->assertSee('Weekly fuel', false);

        $template->update(['is_template' => false]);
        $this->assertSame([], app(TemplateUses::class)->recent($this->owner));

        // Another team's template is never shown, even when a row names it.
        $stranger = User::factory()->withPersonalTeam()->create();
        $theirs = Spreadsheet::create(['uuid' => (string) Str::uuid(), 'owner_id' => $stranger->id, 'team_id' => $stranger->currentTeam->id, 'name' => 'Their prices', 'is_template' => true]);
        app(TemplateUses::class)->record($this->owner, TemplateUses::TEAM, (string) $theirs->id);
        $this->assertSame([], app(TemplateUses::class)->recent($this->owner));
        $this->get('/spreadsheets/create')->assertDontSee('Their prices');
    }

    public function test_a_retired_blueprint_drops_out_of_recently_used(): void
    {
        app(TemplateUses::class)->record($this->owner, TemplateUses::BLUEPRINT, 'stock-register');
        app(TemplateUses::class)->record($this->owner, TemplateUses::BLUEPRINT, 'no-longer-here');

        $this->assertSame(['stock-register'], array_map(fn (array $use) => $use['blueprint']['key'], app(TemplateUses::class)->recent($this->owner)));
    }

    public function test_a_failed_start_is_not_remembered(): void
    {
        $this->post('/spreadsheets/from-template', ['template' => 'nothing-like-it'])->assertSessionHasErrors('template');
        $this->post('/spreadsheets/from-team-template', ['source' => 999999])->assertNotFound();

        $this->assertSame(0, DB::table('sheet_template_uses')->count());
    }

    public function test_the_rows_go_with_the_person(): void
    {
        app(TemplateUses::class)->record($this->owner, TemplateUses::BLUEPRINT, 'stock-register');

        $this->owner->delete();

        $this->assertSame(0, DB::table('sheet_template_uses')->count());
    }
}
