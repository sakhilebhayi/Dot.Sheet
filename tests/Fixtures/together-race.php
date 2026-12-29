<?php

/*
 * Six processes do the same kind of thing at the same moment. Settings and layout keep what everyone added, a template keeps one copy, one address has
 * one open invitation, a step from InfoDot makes one workbook, and nobody is answered with an error. SQLite has one writer at a time, so the test suite
 * cannot show this. It commits rows: never for a real database.
 */

use App\Models\SheetTab;
use App\Models\Spreadsheet;
use App\Models\Team;
use App\Models\User;
use App\Services\InfoDot\SheetWorkReceiver;
use App\Services\SheetSharing;
use App\Services\TemplateCopies;
use App\Services\WorkbookDuplicates;
use Dot\Connect\Jwt\Pass;
use Dot\Connect\Work\WorkOrder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
// Laravel shows an error it was not expecting and then ends with success: here that has to count as a failure.
set_exception_handler(function (Throwable $e): void {
    fwrite(STDERR, 'FAIL '.$e::class.': '.$e->getMessage().' at '.$e->getFile().':'.$e->getLine()."\n");
    exit(1);
});

if (isset($argv[1])) {
    $n = (int) $argv[2];
    $id = json_decode($argv[4], true);
    $owner = User::findOrFail($id['owner']);
    Auth::setUser($owner);
    $sheet = Spreadsheet::findOrFail($id['sheet']);
    $team = Team::findOrFail($sheet->team_id);
    $order = fn (string $source): WorkOrder => new WorkOrder($source, (string) $team->infodot_team_uuid, (string) $owner->infodot_user_uuid, 'Step', null, null, null, ['One', 'Two'], null, 'Race');
    $pass = new Pass('infodot', Pass::SERVICE, ['work'], null, null, null, null, 'race', time() + 60);
    $run = match ($argv[1]) {
        'settings' => fn () => Spreadsheet::updateSettings($sheet->id, fn (array $kept) => [...$kept, "race{$n}" => $n]),
        'layout' => fn () => SheetTab::updateLayout($id['tab'], fn (array $kept) => [...$kept, "race{$n}" => $n]),
        'offer' => fn () => app(SheetSharing::class)->updateTemplate($sheet),
        'start' => fn () => DB::transaction(fn () => app(WorkbookDuplicates::class)->workbook(app(TemplateCopies::class)->toStartFrom($sheet), $owner), 5),
        'invite' => fn () => app(SheetSharing::class)->share($sheet, $owner, "race{$sheet->id}@example.test", 'view', 7),
        'steps' => fn () => app(SheetWorkReceiver::class)->create($order("step:race-{$sheet->id}-{$n}"), $pass),
        'step' => fn () => app(SheetWorkReceiver::class)->create($order("step:race-{$sheet->id}-same"), $pass),
    };
    DB::connection()->getPdo();
    while (microtime(true) < (float) $argv[3]) {
        usleep(200);
    }
    $run();
    echo 'fine';
    exit(0);
}

/** @return array<string, int> what the six said */
function six(string $what, array $ids): array
{
    $start = sprintf('%.4F', microtime(true) + 1.5);
    $all = array_map(fn (int $n): Process => new Process([PHP_BINARY, __FILE__, $what, (string) $n, $start, json_encode($ids)],
        env: ['APP_ENV' => 'testing', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'BROADCAST_CONNECTION' => 'null', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array', 'DB_BUSY_TIMEOUT' => '20000'], timeout: 60), range(0, 5));
    array_walk($all, fn (Process $p) => $p->start());
    array_walk($all, fn (Process $p) => $p->wait());

    return array_count_values(array_map(fn (Process $p): string => $p->isSuccessful() ? $p->getOutput() : 'ERROR '.trim(preg_replace('/\s+/', ' ', mb_substr($p->getOutput().$p->getErrorOutput(), 0, 260))), $all));
}

$bad = 0;
$say = function (string $what, int $round, bool $ok, array $said, string $found, array $want = ['fine' => 6]) use (&$bad): void {
    ksort($said);
    $ok = $ok && $said === $want;
    $bad += $ok ? 0 : 1;
    echo $ok ? 'ok   ' : 'FAIL ', "round {$round}, {$what}: {$found}; ", json_encode($said), "\n";
};

for ($round = 1; $round <= 4; $round++) {
    $owner = User::factory()->withPersonalTeam()->create(['email' => 'race-'.str()->uuid().'@example.test']);
    $team = $owner->ownedTeams()->firstOrFail();
    $owner->forceFill(['current_team_id' => $team->id, 'infodot_user_uuid' => 'race-person-'.$owner->id.'-'.uniqid()])->save();
    $team->forceFill(['infodot_team_uuid' => 'race-co-'.$team->id.'-'.uniqid()])->save();
    $sheet = Spreadsheet::create(['uuid' => (string) str()->uuid(), 'owner_id' => $owner->id, 'team_id' => $team->id, 'name' => 'Race', 'settings' => []]);
    $tab = $sheet->sheetTabs()->firstOrFail();
    $ids = ['owner' => $owner->id, 'sheet' => $sheet->id, 'tab' => $tab->id];
    $kept = fn (?string $json): int => count(array_filter(array_keys(json_decode((string) $json, true) ?? []), fn ($key) => str_starts_with((string) $key, 'race')));
    $copies = fn (): int => DB::table('spreadsheets')->where('frozen_from_id', $sheet->id)->count();

    $said = six('settings', $ids);
    $found = $kept(DB::table('spreadsheets')->where('id', $sheet->id)->value('settings'));
    $say('six settings', $round, $found === 6, $said, "{$found} kept");

    $said = six('layout', $ids);
    $found = $kept(DB::table('sheet_tabs')->where('id', $tab->id)->value('layout'));
    $say('six layout changes', $round, $found === 6, $said, "{$found} kept");

    DB::table('spreadsheets')->where('id', $sheet->id)->update(['is_template' => true]);
    $said = six('start', $ids);
    $say('six start from a template without a copy', $round, $copies() === 1, $said, $copies().' copy');

    $said = six('offer', $ids);
    $say('a template copied again by six', $round, $copies() === 1, $said, $copies().' copy');

    $said = six('invite', $ids);
    $found = DB::table('spreadsheet_invitations')->where('spreadsheet_id', $sheet->id)->count();
    $say('one address invited six times', $round, $found === 1, $said, "{$found} invitation");

    $said = six('steps', $ids);
    $found = DB::table('sheet_infodot_work')->where('source', 'like', "step:race-{$sheet->id}-%")->count();
    $say('six steps from InfoDot', $round, $found === 6, $said, "{$found} workbooks");

    $before = DB::table('spreadsheets')->where('team_id', $team->id)->count();
    $said = six('step', $ids);
    $found = DB::table('spreadsheets')->where('team_id', $team->id)->count() - $before;
    $say('one step from InfoDot sent six times', $round, $found === 1, $said, "{$found} workbook");
}
exit($bad === 0 ? 0 : 1);
