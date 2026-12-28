<?php

namespace Tests\Feature;

use App\Models\Cell;
use App\Models\SheetInfoDotWork;
use App\Models\Spreadsheet;
use App\Models\Team;
use App\Models\User;
use App\Models\WorkbookApproval;
use App\Services\CellWriter;
use Dot\Connect\Tests\Support\FakeHub;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Work contract 0.4.2 in Dot.Sheet (actionable workflows W2): a process step in InfoDot becomes one workbook here, made
 * from the step itself or from a blueprint, owned by the person the step is given to, in the business. It is finished
 * only when someone marks it final or a keeper approves it, and InfoDot hears about every change that matters.
 */
class InfoDotProcessWorkbookTest extends TestCase
{
    use RefreshDatabase;

    private const COMPANY = '11111111-1111-4111-8111-111111111111';

    private const OWNER = '22222222-2222-4222-8222-222222222222';

    private const WRITER = '33333333-3333-4333-8333-333333333333';

    private const READER = '44444444-4444-4444-8444-444444444444';

    private FakeHub $hub;

    private Team $team;

    private User $owner;

    private User $writer;

    private string $source;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();

        config([
            'dotconnect.enabled' => true,
            'dotconnect.platform' => 'sheet',
            'dotconnect.hub' => FakeHub::URL,
            'dotconnect.secret' => Str::random(40),
        ]);

        $this->hub = (new FakeHub)->install();

        $this->owner = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::OWNER]);
        $this->team = Team::factory()->create(['user_id' => $this->owner->id, 'personal_team' => false, 'name' => 'Northwind', 'infodot_team_uuid' => self::COMPANY]);
        $this->owner->forceFill(['current_team_id' => $this->team->id])->save();

        $this->writer = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::WRITER]);
        $this->team->users()->attach($this->writer, ['role' => 'editor']);
        $reader = User::factory()->withPersonalTeam()->create(['infodot_user_uuid' => self::READER]);
        $this->team->users()->attach($reader, ['role' => 'viewer']);

        $this->says(self::OWNER, 'Olu', 'owner');
        $this->says(self::WRITER, 'Thandi', 'editor');
        $this->says(self::READER, 'Ravi', 'viewer');
        $this->source = 'infodot:process-step:'.Str::uuid();
    }

    /** What InfoDot says about a person in Northwind. */
    private function says(string $uuid, string $name, string $role): void
    {
        $this->hub->people[$uuid] = [
            'contract' => 1, 'platform' => 'sheet',
            'person' => ['uuid' => $uuid, 'status' => 'active', 'name' => $name, 'email' => Str::lower($name).'@example.test', 'email_verified' => true],
            'active_company_uuid' => self::COMPANY,
            'companies' => [['uuid' => self::COMPANY, 'name' => 'Northwind', 'personal' => false, 'role' => $role, 'infodot_role' => $role === 'owner' ? 'owner' : 'member',
                'access' => ['allowed' => true, 'reason' => null]]],
        ];
    }

    /** @param  array<string, mixed>  $order */
    private function send(string $for = self::OWNER, array $order = [], string $company = self::COMPANY): TestResponse
    {
        $pass = $this->hub->pass(['aud' => 'sheet', 'sub' => $for, 'use' => 'on_behalf', 'company' => $company, 'role' => 'owner', 'scope' => 'work.create']);

        return $this->withToken($pass)->postJson('/api/connect/v1/work', array_filter($order + [
            'source' => $this->source,
            'kind' => 'workbook',
            'title' => 'Count the stock',
            'instructions' => "Count every shelf.\n=Write totals in column B",
            'checklist' => ['Front shop', 'Store room'],
            'assignee' => self::WRITER,
            'link' => 'https://infodot.test/business/x/processes/runs/1#step-2',
            'context' => 'Month-end stock take (step 1)',
        ], fn ($value) => $value !== null));
    }

    private function workbook(): Spreadsheet
    {
        return Spreadsheet::latest('id')->firstOrFail();
    }

    /** @return array<string, string> the workbook's cells by reference, as typed */
    private function cells(Spreadsheet $workbook): array
    {
        return Cell::where('spreadsheet_id', $workbook->id)->get()
            ->mapWithKeys(fn (Cell $cell) => [chr(65 + $cell->col_index).($cell->row_index + 1) => (string) ($cell->formula ?? $cell->raw_value)])->all();
    }

    private function step(User $user, string $step): TestResponse
    {
        return $this->actingAs($user)->postJson("/spreadsheets/{$this->workbook()->id}/approval/{$step}");
    }

    public function test_a_step_makes_one_workbook_holding_its_instructions_and_checklist(): void
    {
        $first = $this->send()->assertCreated()->assertJson(['source' => $this->source, 'status' => 'open']);
        $this->send()->assertCreated();

        $this->assertSame(1, Spreadsheet::count(), 'A step sent twice makes one workbook.');
        $this->assertSame(1, SheetInfoDotWork::count());

        $workbook = $this->workbook();
        $this->assertSame('Count the stock', $workbook->name);
        $this->assertSame($this->team->id, $workbook->team_id, 'Made in the business the step belongs to.');
        $this->assertSame($this->writer->id, $workbook->owner_id, 'It belongs to the person the step is given to.');

        $cells = $this->cells($workbook);
        $this->assertSame('Count the stock', $cells['A1']);
        $this->assertSame('Count every shelf.', $cells['A3']);
        $this->assertSame('="=Write totals in column B"', $cells['A4'], 'A line that starts with "=" stays text.');
        $this->assertSame('To do', $cells['A6']);
        $this->assertSame('Done', $cells['B6']);
        $this->assertSame('Front shop', $cells['A7']);
        $this->assertSame('Store room', $cells['A8']);
        $first->assertJson(['ref' => $workbook->uuid, 'url' => route('spreadsheets.show', $workbook)]);
    }

    public function test_a_step_can_start_from_a_blueprint(): void
    {
        $this->send(order: ['kind' => 'task-tracker'])->assertCreated();

        $workbook = $this->workbook();
        $this->assertSame('Count the stock', $workbook->name);
        $this->assertGreaterThan(1, $workbook->sheetTabs()->count(), 'The blueprint\'s own sheets come with it.');
    }

    public function test_marking_it_final_finishes_the_step_and_back_to_draft_opens_it_again(): void
    {
        $this->send()->assertCreated();

        $this->actingAs($this->writer)->getJson("/spreadsheets/{$this->workbook()->id}/approval")->assertOk()
            ->assertJsonPath('process_step.context', 'Month-end stock take (step 1)')->assertJsonPath('process_step.help', $this->help());

        $this->step($this->writer, 'final')->assertOk()->assertJsonPath('state', 'final');
        app()->terminate();

        $done = end($this->hub->workUpdates);
        $this->assertSame($this->source, $done['source']);
        $this->assertSame('done', $done['status']);
        $this->assertSame(self::WRITER, $done['done_by']);
        $this->assertNotNull($done['done_at']);

        $this->step($this->writer, 'final')->assertStatus(422);
        $this->step($this->writer, 'draft')->assertOk()->assertJsonPath('state', 'draft');
        app()->terminate();
        $this->assertSame('open', end($this->hub->workUpdates)['status']);
    }

    public function test_an_approval_finishes_the_step_and_reopening_opens_it_again(): void
    {
        $this->send()->assertCreated();
        // Approval needs a keeper other than whoever asks: the business owner, shared in as an admin.
        $this->workbook()->sharedUsers()->attach($this->owner->id, ['permission' => 'admin']);

        $this->step($this->writer, 'ask')->assertOk();
        $this->step($this->writer, 'final')->assertStatus(422);
        $this->step($this->owner, 'decide')->assertStatus(422);
        $this->actingAs($this->owner)->postJson("/spreadsheets/{$this->workbook()->id}/approval/decide", ['approve' => true])->assertOk();
        app()->terminate();

        $this->assertSame('done', end($this->hub->workUpdates)['status']);
        $this->assertSame(self::OWNER, end($this->hub->workUpdates)['done_by']);

        $this->step($this->owner, 'reopen')->assertOk();
        app()->terminate();
        $this->assertSame('open', end($this->hub->workUpdates)['status']);
    }

    public function test_editing_a_cell_starts_the_step(): void
    {
        $this->send()->assertCreated();
        $workbook = $this->workbook();
        $this->travel(5)->seconds();

        app(CellWriter::class)->write($workbook->id, $workbook->sheetTabs()->firstOrFail()->id, [['row' => 6, 'col' => 1, 'value' => 'Yes']], $this->writer->id);

        $pass = $this->hub->pass(['aud' => 'sheet', 'scope' => 'work.read']);
        $this->withToken($pass)->postJson('/api/connect/v1/work/status', ['company' => self::COMPANY, 'sources' => [$this->source]])
            ->assertOk()->assertJsonPath("work.{$this->source}.status", 'started');
    }

    public function test_someone_who_may_only_read_cannot_mark_it_final(): void
    {
        $this->send()->assertCreated();
        $reader = User::where('infodot_user_uuid', self::READER)->firstOrFail();

        $this->step($reader, 'final')->assertForbidden();
        $this->assertSame(0, WorkbookApproval::count());
    }

    public function test_deleting_the_workbook_hands_the_step_back(): void
    {
        $this->send()->assertCreated();

        $this->actingAs($this->writer)->delete(route('spreadsheets.destroy', $this->workbook()))->assertRedirect();
        app()->terminate();

        $this->assertSame('cancelled', end($this->hub->workUpdates)['status']);
        $this->assertSame(1, SheetInfoDotWork::count(), 'The step\'s row stays, so the step still reads as cancelled.');
    }

    public function test_refusals_make_nothing(): void
    {
        $this->send(self::READER)->assertStatus(422)->assertJsonPath('reason', 'not_allowed');
        $this->send(order: ['assignee' => self::READER])->assertStatus(422)->assertJsonPath('reason', 'assignee_not_allowed');
        $this->send(order: ['assignee' => '55555555-5555-4555-8555-555555555555'])->assertStatus(422)->assertJsonPath('reason', 'assignee_not_in_company');
        $this->send(order: ['kind' => 'no-such-blueprint'])->assertStatus(422)->assertJsonPath('reason', 'kind_unknown');
        $this->send(company: '99999999-9999-4999-8999-999999999999')->assertStatus(422)->assertJsonPath('reason', 'company_not_here');

        $this->assertSame(0, Spreadsheet::count());
        $this->assertSame(0, SheetInfoDotWork::count());
    }

    public function test_with_nobody_named_the_workbook_belongs_to_whoever_started_the_run(): void
    {
        $this->send(order: ['assignee' => null, 'kind' => null])->assertCreated();

        $this->assertSame($this->owner->id, $this->workbook()->owner_id);
    }

    public function test_the_status_check_answers_for_this_business_only(): void
    {
        $this->send()->assertCreated();
        $pass = $this->hub->pass(['aud' => 'sheet', 'scope' => 'work.read']);

        $this->withToken($pass)->postJson('/api/connect/v1/work/status', ['company' => self::COMPANY, 'sources' => [$this->source]])
            ->assertOk()->assertJsonPath("work.{$this->source}.status", 'open');
        $this->withToken($pass)->postJson('/api/connect/v1/work/status', ['company' => '99999999-9999-4999-8999-999999999999', 'sources' => [$this->source]])
            ->assertOk()->assertJsonPath('work', []);
    }

    public function test_only_a_step_from_infodot_has_help(): void
    {
        $this->send()->assertCreated();
        $work = SheetInfoDotWork::where('source', $this->source)->firstOrFail();
        $this->assertSame($this->help(), $work->stepHelpUrl());

        foreach ([['link' => null], ['link' => 'http://infodot.test/x'], ['link' => 'javascript:alert(1)'], ['source' => 'brain:action:'.Str::uuid()]] as $change) {
            $this->assertNull((clone $work)->forceFill($change)->stepHelpUrl());
        }
    }

    private function help(): string
    {
        return 'https://infodot.test/steps/'.Str::afterLast($this->source, ':').'/help';
    }
}
