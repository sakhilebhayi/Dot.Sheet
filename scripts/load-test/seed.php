<?php

// EA-8 seed: one team of 30 people, 300 small workbooks (200 cells each) so the dashboard and search have real
// work, one 100,000-cell workbook with a formula per row and a total (the R-35 shape), and one empty workbook
// per person for imports. Usage: php seed.php <app root> <password file>

use App\Models\Spreadsheet;
use App\Models\Team;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

[$_, $root, $passFile] = $argv;
chdir($root);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$password = bin2hex(random_bytes(12));
file_put_contents($passFile, $password);
$hash = Hash::make($password);

$owner = User::forceCreate(['name' => 'Load Owner', 'email' => 'load0@example.test', 'password' => $hash, 'email_verified_at' => now()]);
$team = Team::forceCreate(['user_id' => $owner->id, 'name' => 'Load team', 'personal_team' => false]);
$owner->forceFill(['current_team_id' => $team->id])->save();
$users = [$owner];
for ($i = 1; $i < 30; $i++) {
    $u = User::forceCreate(['name' => "Load User {$i}", 'email' => "load{$i}@example.test", 'password' => $hash, 'email_verified_at' => now(), 'current_team_id' => $team->id]);
    $team->users()->attach($u, ['role' => 'editor']);
    $users[] = $u;
}

$now = now();
$insert = function (array &$batch, bool $flush = false) {
    if ($batch !== [] && ($flush || count($batch) >= 500)) {
        DB::table('cells')->insert($batch);
        $batch = [];
    }
};
$cell = fn (int $s, int $t, int $r, int $c, string $raw, ?string $computed, ?string $formula) => ['spreadsheet_id' => $s, 'sheet_tab_id' => $t, 'row_index' => $r, 'col_index' => $c, 'raw_value' => $raw, 'computed_value' => $computed, 'formula' => $formula, 'updated_at' => $now];

$words = ['Budget', 'Payroll', 'Inventory', 'Sales', 'Forecast', 'Roster', 'Expenses', 'Leads', 'Stock', 'Invoices'];
DB::transaction(function () use ($owner, $team, $words, $cell, $insert) {
    $batch = [];
    for ($w = 0; $w < 300; $w++) {
        $sheet = Spreadsheet::create(['uuid' => (string) Str::uuid(), 'owner_id' => $owner->id, 'team_id' => $team->id, 'name' => $words[$w % 10].' '.(2020 + $w % 7).' #'.$w]);
        $tab = $sheet->sheetTabs()->firstOrFail();
        for ($r = 0; $r < 40; $r++) {
            for ($c = 0; $c < 5; $c++) {
                $v = (string) (($r * 7 + $c * 3 + $w) % 101);
                $batch[] = $cell($sheet->id, $tab->id, $r, $c, $v, $v, null);
                $insert($batch);
            }
        }
    }
    $insert($batch, true);
});

$big = Spreadsheet::create(['uuid' => (string) Str::uuid(), 'owner_id' => $owner->id, 'team_id' => $team->id, 'name' => 'Large ledger']);
$bigTab = $big->sheetTabs()->firstOrFail();
DB::transaction(function () use ($big, $bigTab, $cell, $insert) {
    $batch = [];
    $rows = 10000;
    for ($r = 0; $r < $rows; $r++) {
        $n = $r + 1;
        $batch[] = $cell($big->id, $bigTab->id, $r, 0, 'Row '.$n, 'Row '.$n, null);
        $batch[] = $cell($big->id, $bigTab->id, $r, 1, 'Cape Town', 'Cape Town', null);
        $batch[] = $cell($big->id, $bigTab->id, $r, 2, (string) ($n % 97), (string) ($n % 97), null);
        $batch[] = $cell($big->id, $bigTab->id, $r, 3, (string) ($n % 13), (string) ($n % 13), null);
        $batch[] = $cell($big->id, $bigTab->id, $r, 4, "=C{$n}*D{$n}", (string) (($n % 97) * ($n % 13)), "=C{$n}*D{$n}");
        foreach ([5, 6, 7, 8, 9] as $c) {
            $batch[] = $cell($big->id, $bigTab->id, $r, $c, "t{$c}", "t{$c}", null);
        }
        $insert($batch);
    }
    $batch[] = $cell($big->id, $bigTab->id, $rows, 4, '=SUM(E1:E'.$rows.')', null, '=SUM(E1:E'.$rows.')');
    $insert($batch, true);
});

$imports = [];
foreach ($users as $u) {
    $s = Spreadsheet::create(['uuid' => (string) Str::uuid(), 'owner_id' => $u->id, 'team_id' => $team->id, 'name' => 'Import target '.$u->id]);
    $imports[$u->email] = ['sheet' => $s->id, 'tab' => $s->sheetTabs()->firstOrFail()->id];
}

echo json_encode([
    'big' => ['sheet' => $big->id, 'tab' => $bigTab->id],
    'imports' => $imports,
    'users' => array_map(fn ($u) => $u->email, $users),
    'cells' => DB::table('cells')->count(),
    'workbooks' => Spreadsheet::count(),
], JSON_PRETTY_PRINT), "\n";
