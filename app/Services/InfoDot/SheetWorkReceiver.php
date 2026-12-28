<?php

namespace App\Services\InfoDot;

use App\Actions\Ecosystem\FollowInfoDotContext;
use App\Actions\Ecosystem\ProvisionUserFromInfoDot;
use App\Exceptions\ClaimRequired;
use App\Models\SheetInfoDotWork;
use App\Models\Team;
use App\Models\User;
use App\Models\WorkbookApproval;
use App\Services\StructureVersion;
use App\Services\TemplateCatalogue;
use App\Services\WorkbookBuilder;
use Dot\Connect\Contracts\WorkReceiver;
use Dot\Connect\Exceptions\ConnectUnavailable;
use Dot\Connect\Hub\PersonContext;
use Dot\Connect\Jwt\Pass;
use Dot\Connect\Work\WorkOrder;
use Dot\Connect\Work\WorkReceipt;
use Dot\Connect\Work\WorkRefused;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Work contract 0.4.2 in Dot.Sheet (actionable workflows W2): a process step in InfoDot becomes a workbook here.
 *
 * The kind says what the workbook starts from: `workbook` (or none) is a one-sheet workbook holding the step's title,
 * instructions and checklist (with a Done column); any other kind is a blueprint named by its key (`cash-flow`), the same
 * names the template links use. The workbook is made in the business the order names and belongs to the person the step
 * is given to (or, with nobody named, the person who started the run). Both must be allowed to add workbooks in that
 * business here; InfoDot shows a refusal on the step.
 *
 * A blueprint's company details stay readable placeholders such as [Company name]: nobody sees the company card on this
 * path, and a workbook is filled from it only after the person has seen it (W3), on the new spreadsheet page.
 *
 * The step is finished when someone marks the workbook final or a keeper approves it (both recorded in
 * workbook_approvals), started once a cell is edited after the workbook was made, and cancelled when it is deleted.
 * Opening it is never enough.
 */
class SheetWorkReceiver implements WorkReceiver
{
    /** The kind for a workbook made from the step itself. */
    public const BLANK = 'workbook';

    /** Approval states that mean the workbook is finished. */
    private const FINISHED = [WorkbookApproval::FINAL, WorkbookApproval::APPROVED];

    public function __construct(
        private PersonContext $context,
        private ProvisionUserFromInfoDot $provision,
        private FollowInfoDotContext $follow,
        private TemplateCatalogue $templates,
        private WorkbookBuilder $builder,
    ) {}

    public function create(WorkOrder $order, Pass $pass): WorkReceipt
    {
        $existing = SheetInfoDotWork::where('source', $order->source)->first();

        if ($existing !== null) {
            return self::receipt($existing);
        }

        $kind = $order->kind ?? self::BLANK;
        $blueprint = $kind === self::BLANK ? self::fromStep($order) : $this->templates->find($kind);

        if ($blueprint === null) {
            throw new WorkRefused(WorkRefused::KIND_UNKNOWN);
        }

        $team = Team::where('infodot_team_uuid', $order->companyUuid)->first();

        if ($team === null) {
            throw new WorkRefused(WorkRefused::COMPANY_NOT_HERE);
        }

        $requester = $this->person($order->requestedBy);

        if ($requester === null || ! self::mayAdd($requester, $team)) {
            throw new WorkRefused(WorkRefused::NOT_ALLOWED);
        }

        $owner = $requester;

        if ($order->assigneeUuid !== null) {
            $owner = $this->person($order->assigneeUuid);

            if ($owner === null || ! $owner->belongsToTeam($team)) {
                throw new WorkRefused(WorkRefused::ASSIGNEE_NOT_IN_COMPANY);
            }

            if (! self::mayAdd($owner, $team)) {
                throw new WorkRefused(WorkRefused::ASSIGNEE_NOT_ALLOWED);
            }
        }

        try {
            $work = DB::transaction(function () use ($order, $team, $owner, $blueprint) {
                $spreadsheet = $this->builder->build($blueprint, Str::limit($order->title, 255, ''), $owner, $team->id);

                return SheetInfoDotWork::create([
                    'team_id' => $team->id,
                    'source' => $order->source,
                    'spreadsheet_id' => $spreadsheet->id,
                    'link' => $order->link !== null ? Str::limit($order->link, 500, '') : null,
                    'context' => $order->context !== null ? Str::limit($order->context, 255, '') : null,
                ]);
            }, StructureVersion::MOST_TRIES);
        } catch (UniqueConstraintViolationException) {
            // The same step arrived twice at once: the other request made the workbook. This one's is rolled back.
            $work = SheetInfoDotWork::where('source', $order->source)->firstOrFail();
        }

        return self::receipt($work);
    }

    public function status(string $companyUuid, array $sources): array
    {
        $team = Team::where('infodot_team_uuid', $companyUuid)->first();

        if ($team === null) {
            return [];
        }

        $found = [];

        SheetInfoDotWork::where('team_id', $team->id)->whereIn('source', $sources)->with('spreadsheet')->get()
            ->each(function (SheetInfoDotWork $work) use (&$found) {
                $found[$work->source] = self::receipt($work);
            });

        return $found;
    }

    /** Where the workbook behind a step stands, in the contract's words. */
    public static function receipt(SheetInfoDotWork $work): WorkReceipt
    {
        $spreadsheet = $work->spreadsheet;

        if ($spreadsheet === null) {
            return new WorkReceipt(ref: 'gone-'.$work->id, status: WorkReceipt::CANCELLED);
        }

        $latest = WorkbookApproval::where('spreadsheet_id', $spreadsheet->id)->orderByDesc('id')->first();
        $finished = $latest !== null && in_array($latest->state, self::FINISHED, true);

        $status = match (true) {
            $finished => WorkReceipt::DONE,
            self::edited($spreadsheet->id, $work) => WorkReceipt::STARTED,
            default => WorkReceipt::OPEN,
        };

        $doneBy = $finished && $latest->decided_by !== null
            ? User::whereKey($latest->decided_by)->value('infodot_user_uuid')
            : null;

        return new WorkReceipt(
            ref: (string) $spreadsheet->uuid,
            status: $status,
            url: route('spreadsheets.show', $spreadsheet),
            doneByUuid: is_string($doneBy) && $doneBy !== '' ? $doneBy : null,
            doneAt: $finished ? $latest->created_at?->toIso8601String() : null,
        );
    }

    /** Whether anyone has changed a cell since the workbook was made for the step (the build itself writes history too). */
    private static function edited(int $spreadsheetId, SheetInfoDotWork $work): bool
    {
        return DB::table('cell_history')
            ->join('cells', 'cells.id', '=', 'cell_history.cell_id')
            ->where('cells.spreadsheet_id', $spreadsheetId)
            ->where('cell_history.created_at', '>', $work->created_at)
            ->exists();
    }

    /** Whether a person may add workbooks to this business: a member whose role here includes `create`. */
    private static function mayAdd(User $user, Team $team): bool
    {
        return $user->belongsToTeam($team) && $user->hasTeamPermission($team, 'create');
    }

    /**
     * A one-sheet workbook made from the step: its title, its instructions a line to a row, and its checklist with a
     * Done column to fill in.
     *
     * @return array<string, mixed>
     */
    private static function fromStep(WorkOrder $order): array
    {
        $cells = ['A1' => ['v' => self::text(Str::limit($order->title, 255, '')), 'x' => ['bold' => true, 'font_size' => 16]]];
        $row = 3;

        foreach (preg_split('/\R+/', trim((string) $order->instructions)) ?: [] as $line) {
            if (trim($line) !== '') {
                $cells['A'.$row++] = self::text(trim($line));
            }
        }

        $items = array_values(array_filter($order->checklist, fn (string $item) => trim($item) !== ''));
        $sheet = ['name' => 'Step', 'color' => 'teal', 'widths' => ['A' => 420, 'B' => 100]];

        if ($items !== []) {
            $top = $row; // a blank row above the checklist; the table's heading row is 0-based
            $sheet['table'] = ['at' => $top, 'rows' => count($items), 'columns' => [
                ['heading' => 'To do', 'width' => 420],
                ['heading' => 'Done', 'width' => 100, 'allowed' => ['Yes', 'No']],
            ]];
            foreach ($items as $i => $item) {
                $cells['A'.($top + 2 + $i)] = self::text(Str::limit(trim($item), 500, ''));
            }
        }

        $sheet['cells'] = $cells;

        return ['key' => self::BLANK, 'title' => 'Step', 'sheets' => [$sheet]];
    }

    /** A step's words as a cell: a line starting with "=" is kept as text, not run as a formula. */
    private static function text(string $value): string
    {
        return str_starts_with($value, '=') ? '="'.str_replace('"', '""', $value).'"' : $value;
    }

    /**
     * The local account for an InfoDot person, made from InfoDot's answer when this platform has not met them, and
     * joined to the businesses InfoDot lists for them.
     */
    private function person(string $uuid): ?User
    {
        $user = User::where('infodot_user_uuid', $uuid)->first();

        try {
            if ($user === null) {
                $person = $this->context->for($uuid)['person'] ?? null;

                if (! is_array($person) || ($person['status'] ?? null) !== 'active') {
                    return null;
                }

                $user = ($this->provision)(['user' => [
                    'uuid' => $uuid,
                    'email' => $person['email'] ?? null,
                    'email_verified' => ($person['email_verified'] ?? false) === true,
                    'name' => $person['name'] ?? null,
                ]]);
            }

            if ($user !== null && ($this->follow)($user) === FollowInfoDotContext::ENDED) {
                return null;
            }
        } catch (ClaimRequired) {
            // A local account with that address is waiting for its owner to prove it: nothing is linked on their behalf.
            return null;
        } catch (ConnectUnavailable) {
            // InfoDot could not be asked: go on with what is known here, and refuse if that is not enough.
        }

        return $user;
    }
}
