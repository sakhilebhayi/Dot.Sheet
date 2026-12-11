<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WorkbookApproval extends Model
{
    public const WAITING = 'waiting';

    public const APPROVED = 'approved';

    public const RETURNED = 'returned';

    public const REOPENED = 'reopened';

    public const WITHDRAWN = 'withdrawn';

    /** Someone who can edit says the workbook is finished. Unlike an approval it needs nobody else and seals nothing. */
    public const FINAL = 'final';

    /** A final workbook put back to draft. */
    public const DRAFT = 'draft';

    protected $fillable = ['spreadsheet_id', 'requested_by', 'decided_by', 'state', 'note'];
}
