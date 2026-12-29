<?php

namespace App\Services;

use App\Models\Spreadsheet;
use Carbon\CarbonInterface;

/**
 * A team template's frozen copy (connected template library T5, owner decision 2026-12-13). Offering a workbook as a
 * template saves a copy of it as it is; every new workbook started from the template is made from that copy, so the
 * work and figures people keep adding to the original do not reach the team's new workbooks until someone who may
 * manage its sharing presses "Update the template". Taking it off, or moving the workbook out of the team, drops the
 * copy. Call inside the write transaction.
 */
class TemplateCopies
{
    public function __construct(private WorkbookDuplicates $duplicates) {}

    public function of(Spreadsheet $original): ?Spreadsheet
    {
        return Spreadsheet::withoutGlobalScope(Spreadsheet::ORIGINALS)->where('frozen_from_id', $original->id)->first();
    }

    /** When the copy now in use was saved, or null when there is none. */
    public function takenAt(Spreadsheet $original): ?CarbonInterface
    {
        return $this->of($original)?->created_at;
    }

    /**
     * Save the workbook as it is now as its template copy, in place of any earlier one.
     *
     * @throws DuplicateRefused
     */
    public function take(Spreadsheet $original): Spreadsheet
    {
        $this->hold($original);
        $this->drop($original);

        return $this->duplicates->frozen($original);
    }

    public function drop(Spreadsheet $original): void
    {
        Spreadsheet::withoutGlobalScope(Spreadsheet::ORIGINALS)->where('frozen_from_id', $original->id)->get()->each->delete();
    }

    /**
     * The copy new workbooks start from. A template offered before copies were kept gets its copy the first time
     * someone starts from it, unless the migration took one already.
     *
     * @throws DuplicateRefused
     */
    public function toStartFrom(Spreadsheet $original): Spreadsheet
    {
        $copy = $this->of($original);
        if ($copy === null) {
            $this->hold($original);
            $copy = $this->of($original) ?? $this->take($original); // someone else may have made it while this one waited
        }

        return $copy;
    }

    /** One template keeps one copy: whoever makes it waits here for anyone else who is making it. Call inside a transaction. */
    private function hold(Spreadsheet $original): void
    {
        Spreadsheet::withoutGlobalScopes()->whereKey($original->id)->lockForUpdate()->value('id');
    }
}
