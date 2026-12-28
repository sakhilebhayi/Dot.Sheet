<?php

namespace App\Services;

use App\Models\Spreadsheet;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * "Recently used" on the new spreadsheet page (connected template library T5): the templates a person started a
 * workbook from, newest first. Read back through what the person may still start from today: a blueprint must still be
 * published, a team template must still be offered as one, in a team the person is still on.
 */
class TemplateUses
{
    public const BLUEPRINT = 'blueprint';

    public const TEAM = 'team';

    /** How many the page shows. */
    public const SHOWN = 4;

    public function __construct(private TemplateCatalogue $templates) {}

    public function record(User $user, string $kind, string $ref): void
    {
        DB::table('sheet_template_uses')->upsert(
            [['user_id' => $user->id, 'kind' => $kind, 'ref' => $ref, 'used_at' => now()]],
            ['user_id', 'kind', 'ref'],
            ['used_at'],
        );
    }

    /**
     * @return list<array{kind: string, blueprint: array<string, mixed>|null, workbook: Spreadsheet|null}>
     */
    public function recent(User $user): array
    {
        $uses = DB::table('sheet_template_uses')->where('user_id', $user->id)
            ->orderByDesc('used_at')->orderByDesc('id')->limit(self::SHOWN * 3)->get(['kind', 'ref']);

        $teamIds = $uses->where('kind', self::TEAM)->pluck('ref')->map(fn ($ref) => (int) $ref)->all();
        $workbooks = $teamIds === [] ? collect() : Spreadsheet::where('is_template', true)
            ->whereIn('team_id', $user->allTeams()->pluck('id'))->whereKey($teamIds)
            ->with('team:id,name')->get(['id', 'name', 'team_id'])->keyBy('id');

        $recent = [];
        foreach ($uses as $use) {
            $item = match ($use->kind) {
                self::BLUEPRINT => ($blueprint = $this->templates->find((string) $use->ref)) ? ['kind' => self::BLUEPRINT, 'blueprint' => $blueprint, 'workbook' => null] : null,
                self::TEAM => ($workbook = $workbooks->get((int) $use->ref)) ? ['kind' => self::TEAM, 'blueprint' => null, 'workbook' => $workbook] : null,
                default => null,
            };
            if ($item !== null) {
                $recent[] = $item;
            }
            if (count($recent) === self::SHOWN) {
                break;
            }
        }

        return $recent;
    }
}
