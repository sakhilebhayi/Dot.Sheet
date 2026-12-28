<?php

namespace App\Services\Connect;

use App\Models\Spreadsheet;
use App\Models\Team;
use Dot\Connect\Contracts\RecordsProvider;
use Dot\Connect\Contracts\ReferenceOpener;
use Dot\Connect\Contracts\SummaryProvider;
use Dot\Connect\Jwt\Pass;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * What Dot.Sheet answers on the routes every platform shares (R-81): counts for a business's overview, a look-up of
 * workbooks by name, and where a referenced workbook opens. For a person, only the workbooks that person can reach.
 */
class SheetConnect implements RecordsProvider, ReferenceOpener, SummaryProvider
{
    /** Totals only: how many workbooks the business has, and when one last changed. Never a name or a figure from a cell. */
    public function summary(string $companyUuid, Pass $pass): ?array
    {
        $workbooks = $this->workbooks($companyUuid, $pass);

        if ($workbooks === null) {
            return null;
        }

        $latest = (clone $workbooks)->max('updated_at');

        return [
            'workbooks' => (clone $workbooks)->count(),
            'last_change_at' => $latest ? Carbon::parse($latest)->toIso8601String() : null,
        ];
    }

    public function records(string $companyUuid, array $query, Pass $pass): ?array
    {
        if ($query['type'] !== 'workbook') {
            return null;
        }

        $workbooks = $this->workbooks($companyUuid, $pass);

        if ($workbooks === null) {
            return [];
        }

        return self::named($workbooks, $query['search'])->orderByDesc('updated_at')->limit($query['limit'])->get(['uuid', 'name'])
            ->map(fn (Spreadsheet $workbook) => ['uuid' => (string) $workbook->uuid, 'type' => 'workbook', 'label' => (string) $workbook->name])->all();
    }

    public function open(string $type, string $uuid, Pass $pass): ?array
    {
        if ($type !== 'workbook' || $pass->companyUuid === null) {
            return null;
        }

        $workbook = $this->workbooks($pass->companyUuid, $pass)?->where('uuid', $uuid)->first();

        return $workbook === null ? null : ['url' => route('spreadsheets.show', $workbook), 'label' => (string) $workbook->name];
    }

    /**
     * The business's workbooks; for a person, the ones they can reach. Null when the business is not known here or
     * the person is not in it.
     *
     * @return Builder<Spreadsheet>|null
     */
    public function workbooks(string $companyUuid, Pass $pass): ?Builder
    {
        if ($pass->isForPerson()) {
            $acting = ActingPerson::from($pass);

            return $acting->ok() && $acting->team->infodot_team_uuid === $companyUuid
                ? Spreadsheet::query()->reachableBy($acting->user)->where('team_id', $acting->team->id)
                : null;
        }

        $team = Team::query()->where('infodot_team_uuid', $companyUuid)->first();

        return $team === null ? null : Spreadsheet::query()->where('team_id', $team->id);
    }

    /**
     * @param  Builder<Spreadsheet>  $workbooks
     * @return Builder<Spreadsheet>
     */
    public static function named(Builder $workbooks, string $search): Builder
    {
        foreach (preg_split('/\s+/', mb_strtolower(trim($search)), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            $workbooks->whereRaw("lower(name) LIKE ? ESCAPE '!'", ['%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $word).'%']);
        }

        return $workbooks;
    }
}
