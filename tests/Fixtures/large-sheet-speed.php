<?php

/*
 * For the MariaDB rehearsal: how long the everyday things take on a sheet of 24,000 cells, 4,000 of them formulas, through the application's own
 * pages; and what a person is told when someone else holds the workbook. Run it once for each database and compare. It commits rows: never for a
 * real database.
 */

use App\Models\Spreadsheet;
use App\Models\User;
use App\Services\StructureVersion;
use App\Services\WriteLock;
use Illuminate\Contracts\Console\Kernel as Console;
use Illuminate\Contracts\Http\Kernel as Http;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

// As in a test: no form key is asked for.
putenv('APP_ENV=testing');
$_ENV['APP_ENV'] = $_SERVER['APP_ENV'] = 'testing';

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Console::class)->bootstrap();
// Laravel shows an error it was not expecting and then ends with success: here that has to count as a failure.
set_exception_handler(function (Throwable $e): void {
    fwrite(STDERR, 'FAIL '.$e::class.': '.$e->getMessage().' at '.$e->getFile().':'.$e->getLine()."\n");
    exit(1);
});
config(['sheet.structure_ops_enabled' => true, 'session.driver' => 'array', 'cache.default' => 'array', 'queue.default' => 'sync', 'broadcasting.default' => 'null']);

const ROWS = 2000;
const TIMES = 7;

$user = User::factory()->withPersonalTeam()->create(['email' => 'speed-'.str()->uuid().'@example.test']);
$sheet = Spreadsheet::create(['uuid' => (string) str()->uuid(), 'owner_id' => $user->id, 'team_id' => $user->ownedTeams()->firstOrFail()->id, 'name' => 'Speed']);
$tab = $sheet->sheetTabs()->firstOrFail();
$rows = [];
for ($r = 0; $r < ROWS; $r++) {
    for ($c = 0; $c < 12; $c++) {
        $n = $r + 1;
        $value = match ($c) {
            0 => "Customer {$n}", 10 => "=B{$n}*C{$n}", 11 => "=SUM(B{$n}:I{$n})", default => (string) ($n * $c % 997)
        };
        $formula = $value[0] === '=' ? $value : null;
        $rows[] = ['spreadsheet_id' => $sheet->id, 'sheet_tab_id' => $tab->id, 'row_index' => $r, 'col_index' => $c, 'raw_value' => $value, 'computed_value' => $formula ? null : $value, 'formula' => $formula, 'updated_at' => now()];
    }
}
DB::transaction(fn () => array_map(fn (array $chunk) => DB::table('cells')->insert($chunk), array_chunk($rows, 300)));

$http = $app->make(Http::class);
$ask = function (string $method, string $path, array $body = []) use ($app, $http, $user): array {
    $app->forgetScopedInstances();
    Auth::guard('web')->setUser($user);
    $request = Request::create($path, $method, $method === 'GET' ? $body : [], [], [], ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json'], $method === 'GET' ? null : json_encode($body));
    $start = hrtime(true);
    $response = $http->handle($request);
    $ms = (hrtime(true) - $start) / 1e6;
    $http->terminate($request, $response);

    return [$response->getStatusCode(), $ms, json_decode((string) $response->getContent(), true) ?? []];
};
$at = "/spreadsheets/{$sheet->id}/tabs/{$tab->id}";
$ok = true;
$say = function (string $what, array $answers) use (&$ok): void {
    $codes = array_unique(array_column($answers, 0));
    $ok = $ok && $codes === [200];
    $ms = array_column($answers, 1);
    sort($ms);
    printf("%-34s middle %7.0f ms, slowest %7.0f ms, answers %s\n", $what, $ms[intdiv(count($ms), 2)], max($ms), implode(' ', $codes));
};
$now = fn (): int => StructureVersion::current($sheet->id);

echo DB::getDriverName(), ', ', count($rows), " cells\n";
$say('first opening, works out formulas', [$ask('GET', "$at/sheet")]);
$say('open the sheet', array_map(fn () => $ask('GET', "$at/sheet"), range(1, TIMES)));
$say('read a screen of cells', array_map(fn ($i) => $ask('GET', "$at/cells", ['r1' => $i * 200, 'r2' => $i * 200 + 100]), range(1, TIMES)));
$say('type in one cell', array_map(fn ($i) => $ask('POST', "$at/cells", ['version' => $now(), 'edits' => [['row' => $i, 'col' => 1, 'value' => (string) (5000 + $i)]]]), range(1, TIMES)));
$say('insert a row near the top', array_map(fn () => $ask('POST', "$at/structure", ['version' => $now(), 'action' => 'insert', 'axis' => 'row', 'at' => 3, 'count' => 1]), range(1, TIMES)));
$say('find a word', array_map(fn ($i) => $ask('GET', "$at/find", ['q' => "Customer 19{$i}"]), range(1, TIMES)));

$last = ROWS + TIMES;
$sum = DB::table('cells')->where('sheet_tab_id', $tab->id)->where('row_index', $last - 1)->pluck('computed_value', 'col_index');
$right = array_sum(array_map(fn (int $c) => (int) ($sum[$c] ?? 0), range(1, 8)));
if ($ok && ((int) $sum[11] !== $right || (int) $sum[10] !== (int) $sum[1] * (int) $sum[2])) {
    echo "FAIL the last row shows {$sum[10]} and {$sum[11]}\n";
    $ok = false;
}

// Someone else holds the workbook and does not let go.
if (DB::getDriverName() !== 'sqlite') {
    config(['database.connections.other' => config('database.connections.'.DB::getDefaultConnection())]);
    $version = $now();
    DB::connection('other')->beginTransaction();
    DB::connection('other')->table('spreadsheets')->where('id', $sheet->id)->lockForUpdate()->first();
    [$code, $ms, $body] = $ask('POST', "$at/cells", ['version' => $version, 'edits' => [['row' => 1, 'col' => 1, 'value' => '1']]]);
    DB::connection('other')->rollBack();
    $polite = $code === 503 && ($body['message'] ?? '') === WriteLock::BUSY_MESSAGE && $ms > 5000 && $ms < 20000;
    printf("%s a save on a busy sheet is told so after %.1f s (answer %d)\n", $polite ? 'ok  ' : 'FAIL', $ms / 1000, $code);
    [$code] = $ask('POST', "$at/cells", ['version' => $now(), 'edits' => [['row' => 1, 'col' => 1, 'value' => '1']]]);
    echo $code === 200 ? "ok   and the next save works\n" : "FAIL the next save answered {$code}\n";
    $ok = $ok && $polite && $code === 200;
}
exit($ok ? 0 : 1);
