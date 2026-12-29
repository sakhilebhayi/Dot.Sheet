<?php

/*
 * For the MariaDB rehearsal: six people type, insert rows, add sheets and read at the same time, each from their own process, through the
 * application's own pages. Three share one workbook and three have their own. Nobody may be answered with an error or told the sheet is busy, nothing
 * that was accepted may go missing, and every formula must show what a fresh calculation shows. It commits rows: never for a real database.
 */

use App\Models\Spreadsheet;
use App\Models\User;
use App\Services\Formula\Recalculator;
use App\Services\StructureVersion;
use Illuminate\Contracts\Console\Kernel as Console;
use Illuminate\Contracts\Http\Kernel as Http;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Console::class)->bootstrap();
// Laravel shows an error it was not expecting and then ends with success: here that has to count as a failure.
set_exception_handler(function (Throwable $e): void {
    fwrite(STDERR, 'FAIL '.$e::class.': '.$e->getMessage().' at '.$e->getFile().':'.$e->getLine()."\n");
    exit(1);
});
config(['sheet.structure_ops_enabled' => true]);

const PEOPLE = 6;
const TURNS = 30;

if (($argv[1] ?? '') === 'work') {
    [$person, $sheet, $tab, $userId] = array_map('intval', array_slice($argv, 2, 4));
    $user = User::findOrFail($userId);
    $http = $app->make(Http::class);
    $did = ['typed' => [], 'inserted' => 0, 'sheets' => 0, 'read' => 0, 'again' => 0, 'busy' => 0, 'errors' => []];

    $ask = function (string $method, string $path, array $body = []) use ($app, $http, $user, &$did): array {
        $app->forgetScopedInstances();
        Auth::guard('web')->setUser($user);
        $request = Request::create($path, $method, $method === 'GET' ? $body : [], [], [], ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], $method === 'GET' ? null : json_encode($body));
        $response = $http->handle($request);
        $http->terminate($request, $response);
        $code = $response->getStatusCode();
        if ($code === 503) {
            $did['busy']++;
        } elseif ($code >= 400 && $code !== 409) {
            $why = isset($response->exception) ? $response->exception->getMessage() : (string) $response->getContent();
            $did['errors'][] = "$method ".preg_replace('/\d+/', 'N', $path)." answered $code: ".preg_replace(['/^.*SQL: /s', '/\d+/'], ['', 'N'], mb_substr($why, 0, 1500));
        }

        return [$code, json_decode((string) $response->getContent(), true) ?? []];
    };
    // A screen that is out of date (409) loads the sheet again and repeats the change, as the browser does.
    $change = function (string $path, array $body) use ($ask, $sheet, &$did): array {
        for ($try = 0; $try < 40; $try++) {
            $answer = $ask('POST', $path, ['version' => StructureVersion::current($sheet)] + $body);
            if ($answer[0] !== 409) {
                return $answer;
            }
            $did['again']++;
        }
        $did['errors'][] = 'still out of date after 40 tries';

        return $answer;
    };

    $at = "/spreadsheets/$sheet/tabs/$tab";
    for ($turn = 1; $turn <= TURNS; $turn++) {
        $text = "p{$person}t{$turn}";
        for ($row = 5 + $turn * 3; $row < 400; $row++) {
            [$code, $said] = $change("$at/cells", ['edits' => [['row' => $row, 'col' => $person, 'value' => $text, 'was' => '']]]);
            if ($code !== 200) {
                break;
            }
            if (($said['conflicts'] ?? []) === []) {
                $did['typed'][] = $text;
                break;
            }
        }
        if ($turn % 5 === $person % 5) {
            [$code] = $change("$at/structure", ['action' => 'insert', 'axis' => 'row', 'at' => 3, 'count' => 1]);
            $did['inserted'] += $code === 200 ? 1 : 0;
        }
        if ($turn % 10 === $person) {
            [$code] = $ask('POST', "/spreadsheets/$sheet/tabs");
            $did['sheets'] += $code === 200 ? 1 : 0;
        }
        [$code] = $ask('GET', "$at/sheet");
        $did['read'] += $code === 200 ? 1 : 0;
    }
    echo "\nDID".json_encode($did);
    exit(0);
}

$make = function (User $owner): array {
    $sheet = Spreadsheet::create(['uuid' => (string) str()->uuid(), 'owner_id' => $owner->id, 'team_id' => $owner->ownedTeams()->firstOrFail()->id, 'name' => 'Race']);
    $tab = $sheet->sheetTabs()->firstOrFail();
    foreach (range(1, PEOPLE) as $col) {
        $letter = chr(65 + $col);
        DB::table('cells')->insert(['spreadsheet_id' => $sheet->id, 'sheet_tab_id' => $tab->id, 'row_index' => 0, 'col_index' => $col, 'raw_value' => "=COUNTA({$letter}3:{$letter}500)", 'formula' => "=COUNTA({$letter}3:{$letter}500)", 'updated_at' => now()]);
    }

    return [$sheet->id, $tab->id, $owner->id];
};
$shared = $make(User::factory()->withPersonalTeam()->create(['email' => 'race-'.str()->uuid().'@example.test']));
$places = [$shared, $shared, $shared];
while (count($places) < PEOPLE) {
    $places[] = $make(User::factory()->withPersonalTeam()->create(['email' => 'race-'.str()->uuid().'@example.test']));
}

$all = array_map(fn (int $n): Process => new Process(
    [PHP_BINARY, __FILE__, 'work', (string) $n, ...array_map('strval', $places[$n - 1])],
    env: ['APP_ENV' => 'testing', 'CACHE_STORE' => 'array', 'SESSION_DRIVER' => 'array', 'BROADCAST_CONNECTION' => 'null', 'QUEUE_CONNECTION' => 'sync', 'DB_BUSY_TIMEOUT' => '20000'],
    timeout: 150,
), range(1, PEOPLE));
$start = microtime(true);
array_walk($all, fn (Process $p) => $p->start());
array_walk($all, fn (Process $p) => $p->wait());
$seconds = round(microtime(true) - $start, 1);

$sum = ['typed' => 0, 'inserted' => 0, 'sheets' => 0, 'read' => 0, 'again' => 0, 'busy' => 0, 'errors' => 0, 'dead' => 0, 'lost' => 0, 'twice' => 0, 'wrong' => 0];
$said = [];
foreach ($all as $i => $process) {
    $out = json_decode((string) last(explode("\nDID", $process->getOutput())), true);
    if (! is_array($out)) {
        $sum['dead']++;
        $said[] = mb_substr($process->getOutput().$process->getErrorOutput(), 0, 300);

        continue;
    }
    foreach (['inserted', 'sheets', 'read', 'again', 'busy'] as $key) {
        $sum[$key] += $out[$key];
    }
    $sum['typed'] += count($out['typed']);
    $sum['errors'] += count($out['errors']);
    array_push($said, ...$out['errors']);
    foreach ($out['typed'] as $text) {
        $held = DB::table('cells')->where('sheet_tab_id', $places[$i][1])->where('raw_value', $text)->count();
        $sum['lost'] += $held === 0 ? 1 : 0;
        $sum['twice'] += $held > 1 ? 1 : 0;
    }
}
foreach (array_unique($places, SORT_REGULAR) as [$sheet, $tab]) {
    $shown = fn () => DB::table('cells')->where('sheet_tab_id', $tab)->whereNotNull('formula')->orderBy('col_index')->pluck('computed_value', 'col_index')->all();
    app(Recalculator::class)->ensureBuilt($sheet, $tab);
    $before = $shown();
    DB::transaction(fn () => app(Recalculator::class)->rebuildTab($sheet, $tab));
    $sum['wrong'] += count(array_diff_assoc($shown(), $before));
}

$ok = $sum['typed'] === PEOPLE * TURNS && $sum['busy'] + $sum['errors'] + $sum['dead'] + $sum['lost'] + $sum['twice'] + $sum['wrong'] === 0;
echo $ok ? 'ok   ' : 'FAIL ', PEOPLE, ' people, ', TURNS, " turns each, {$seconds} s: ", json_encode($sum), "\n";
foreach (array_slice(array_count_values(array_map(fn (string $e) => mb_substr($e, 0, 330), $said)), 0, 8) as $error => $times) {
    echo "  {$times} x {$error}\n";
}
if (! $ok && DB::getDriverName() !== 'sqlite') {
    preg_match('/LATEST DETECTED DEADLOCK\n-+\n(.*?)\n-+\nTRANSACTIONS/s', DB::select('show engine innodb status')[0]->Status, $last);
    echo preg_replace('/^ \d+: len.*\n/m', '', $last[1] ?? ''), "\n";
}
exit($ok ? 0 : 1);
