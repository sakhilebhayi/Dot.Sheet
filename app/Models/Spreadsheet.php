<?php

namespace App\Models;

use App\Services\StructureVersion;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class Spreadsheet extends Model
{
    protected $fillable = [
        'uuid',
        'owner_id',
        'team_id',
        'name',
        'settings',
        'public_enabled',
        'public_token',
        'public_expires_at',
        'is_template',
    ];

    protected $casts = [
        'settings' => 'json',
        'public_enabled' => 'boolean',
        'is_template' => 'boolean',
        'public_expires_at' => 'datetime',
    ];

    /**
     * The scope that keeps frozen template copies out of every list, search and address (T5). A frozen copy is what
     * a team template's new workbooks start from; only TemplateCopies reads it, through withoutGlobalScope.
     */
    public const ORIGINALS = 'originals';

    protected static function booted(): void
    {
        static::addGlobalScope(self::ORIGINALS, fn (Builder $query) => $query->whereNull($query->qualifyColumn('frozen_from_id')));

        // A workbook offered as a template takes its frozen copy with it. (Deleting a team removes both through the
        // database; a copy is owned by the team's owner, so it never outlives its team.)
        static::deleting(function (Spreadsheet $spreadsheet) {
            if ($spreadsheet->frozen_from_id === null) {
                static::withoutGlobalScope(self::ORIGINALS)->where('frozen_from_id', $spreadsheet->id)->get()->each->delete();
            }
        });

        // Every spreadsheet needs at least one tab to open into -- mirrors
        // what a new file in Sheets/Excel looks like on creation.
        // A workbook made for an InfoDot process step hands the step back when it is deleted.
        static::deleting(fn (Spreadsheet $spreadsheet) => SheetInfoDotWork::reportFor($spreadsheet->id));

        static::created(function (Spreadsheet $spreadsheet) {
            $spreadsheet->sheetTabs()->create([
                'name' => 'Sheet1',
                'sort_order' => 0,
            ]);
        });
    }

    /**
     * Workbooks this person can reach: their own (a team workbook only while they are still in its team),
     * ones shared with them, and their teams' workbooks. The three ways are ORed inside one group, so a
     * condition added after this scope is ANDed with the whole group.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeReachableBy($query, User $user)
    {
        $teamIds = $user->allTeams()->pluck('id');

        return $query->where(function ($reach) use ($user, $teamIds) {
            $reach->where(fn ($own) => $own->where('owner_id', $user->id)
                ->where(fn ($place) => $place->whereNull('team_id')->orWhereIn('team_id', $teamIds)))
                ->orWhereHas('sharedUsers', fn ($shared) => $shared->where('user_id', $user->id))
                ->orWhereIn('team_id', $teamIds);
        });
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Team, $this>
     */
    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function cells(): HasMany
    {
        return $this->hasMany(Cell::class);
    }

    public function sheetTabs(): HasMany
    {
        return $this->hasMany(SheetTab::class);
    }

    public function defaultSheetTab(): ?SheetTab
    {
        return $this->sheetTabs()->orderBy('hidden')->orderBy('sort_order')->orderBy('id')->first();
    }

    /**
     * @return BelongsToMany<User, $this>
     */
    public function sharedUsers(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'spreadsheet_user')
            ->withPivot('permission')
            ->withTimestamps();
    }

    public function aiPrompts(): HasMany
    {
        return $this->hasMany(AiPrompt::class);
    }

    public function comments(): HasMany
    {
        return $this->hasMany(Comment::class);
    }

    public function versions(): HasMany
    {
        return $this->hasMany(SpreadsheetVersion::class);
    }

    /**
     * @return HasMany<SpreadsheetInvitation, $this>
     */
    public function invitations(): HasMany
    {
        return $this->hasMany(SpreadsheetInvitation::class);
    }

    public function workflowExecutionLogs(): HasMany
    {
        return $this->hasMany(WorkflowExecutionLog::class);
    }

    /**
     * Change the settings JSON without losing anyone else's keys: read, change and write inside one
     * transaction that holds the write lock (BEGIN IMMEDIATE on SQLite, a row lock elsewhere), so two
     * writers cannot both start from the same old copy and the later one overwrite the earlier.
     *
     * @param  callable(array<string, mixed>): array<string, mixed>  $change  receives the stored settings, returns the new ones
     * @return array<string, mixed> the stored settings after the change
     */
    public static function updateSettings(int $id, callable $change): array
    {
        return DB::transaction(function () use ($id, $change) {
            $spreadsheet = static::query()->lockForUpdate()->findOrFail($id);
            $settings = is_array($spreadsheet->settings) ? $spreadsheet->settings : [];

            $new = $change($settings);

            $spreadsheet->settings = $new;
            $spreadsheet->save();

            return $new;
        }, StructureVersion::MOST_TRIES);
    }

    public function publicLinkIsActive(): bool
    {
        if (! $this->public_enabled || ! $this->public_token) {
            return false;
        }

        if ($this->public_expires_at && $this->public_expires_at->isPast()) {
            return false;
        }

        return true;
    }
}
