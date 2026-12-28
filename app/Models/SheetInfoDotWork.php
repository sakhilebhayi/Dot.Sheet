<?php

namespace App\Models;

use App\Services\InfoDot\SheetWorkReceiver;
use Dot\Connect\Work\WorkUpdates;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A step of a business process in InfoDot that is done here as a workbook (work contract 0.4.2): the source names the
 * step, the spreadsheet is the one made for it. Read only by the work receiver and the approval panel, both of which
 * filter by team or workbook themselves.
 *
 * @property int $id
 * @property int $team_id
 * @property string $source
 * @property int|null $spreadsheet_id
 * @property string|null $link
 * @property string|null $context
 * @property Carbon|null $created_at
 * @property-read Spreadsheet|null $spreadsheet
 */
class SheetInfoDotWork extends Model
{
    protected $table = 'sheet_infodot_work';

    protected $guarded = ['id'];

    /**
     * Where InfoDot explains this step: only a step InfoDot sent, on the site its own link leads to. InfoDot decides there who
     * may read it; nothing about the work goes along.
     */
    public function stepHelpUrl(): ?string
    {
        if (preg_match('/^infodot:process-step:([0-9a-f-]{36})$/', (string) $this->source, $step) !== 1) {
            return null;
        }

        $site = parse_url((string) $this->link);

        return is_array($site) && ($site['scheme'] ?? null) === 'https' && isset($site['host']) ? 'https://'.$site['host'].'/steps/'.$step[1].'/help' : null;
    }

    /**
     * Tell InfoDot where the step behind this workbook stands, straight after the response. The rows are found now,
     * because a deleted workbook's rows lose their spreadsheet_id. A failure is left for InfoDot's own check.
     */
    public static function reportFor(int $spreadsheetId): void
    {
        $ids = self::where('spreadsheet_id', $spreadsheetId)->pluck('id')->all();

        if ($ids === []) {
            return;
        }

        dispatch(function () use ($ids) {
            self::whereKey($ids)->with('spreadsheet')->get()
                ->each(fn (self $work) => app(WorkUpdates::class)->tryReport($work->source, SheetWorkReceiver::receipt($work)));
        })->afterResponse();
    }

    /** @return BelongsTo<Spreadsheet, $this> */
    public function spreadsheet(): BelongsTo
    {
        return $this->belongsTo(Spreadsheet::class);
    }
}
