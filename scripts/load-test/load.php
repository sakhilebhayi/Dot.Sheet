<?php

// EA-8 load driver. Real HTTP against a running Dot.Sheets, one cookie session per virtual person (signed in through
// the login form), a fixed number of requests in flight. Prints p50/p95/p99 per scenario as JSON.
// Usage: php load.php <base url> <seed.json> <password file> <out.json> [concurrency]

[$_, $base, $seedFile, $passFile, $out] = $argv;
$concurrency = (int) ($argv[5] ?? 10);
$seed = json_decode(file_get_contents($seedFile), true);
$password = trim(file_get_contents($passFile));
$big = $seed['big'];
$jarDir = sys_get_temp_dir().'/ea8-jars-'.getmypid();
@mkdir($jarDir);

function http(string $method, string $url, array $opts = []): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 120] + $opts);
    $body = curl_exec($ch);
    $info = curl_getinfo($ch);

    return [$info['http_code'], (string) $body, $info];
}

// ---- sign everyone in
$people = [];
foreach ($seed['users'] as $email) {
    $jar = "$jarDir/".md5($email);
    $c = [CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar];
    [, $page] = http('GET', "$base/login", $c);
    preg_match('/name="_token" value="([^"]+)"/', $page, $m) or exit("no login token for $email\n");
    [$code] = http('POST', "$base/login", $c + [CURLOPT_POSTFIELDS => http_build_query(['_token' => $m[1], 'email' => $email, 'password' => $password])]);
    [, $dash] = http('GET', "$base/dashboard", $c);
    preg_match('/name="csrf-token" content="([^"]+)"/', $dash, $t) or exit("sign-in failed for $email (login answered $code)\n");
    $people[] = ['email' => $email, 'jar' => $jar, 'csrf' => $t[1]];
}
[$code, $sheetJson] = http('GET', "$base/spreadsheets/{$big['sheet']}/tabs/{$big['tab']}/sheet", [CURLOPT_COOKIEFILE => $people[0]['jar'], CURLOPT_HTTPHEADER => ['Accept: application/json']]);
$version = (int) (json_decode($sheetJson, true)['version'] ?? 0);
fwrite(STDERR, count($people)." people signed in; structure version $version (sheet answered $code)\n");

// Warm the big sheet's formula graph once, as the first visitor of the day would.
http('GET', "$base/spreadsheets/{$big['sheet']}", [CURLOPT_COOKIEFILE => $people[0]['jar']]);

$csv = (function () {
    $lines = ['Date,Region,Item,Units,Price,Total'];
    for ($i = 1; $i <= 3000; $i++) {
        $lines[] = sprintf('2026-%02d-%02d,Region %d,Item %d,%d,%.2f,%.2f', $i % 12 + 1, $i % 28 + 1, $i % 9, $i % 50, $i % 30, $i % 50, ($i % 30) * 1.5, ($i % 30) * 1.5 * ($i % 50));
    }
    $file = sys_get_temp_dir().'/ea8-import.csv';
    file_put_contents($file, implode("\n", $lines)."\n");

    return $file;
})();

// ---- a scenario: $make(int $i, array $person) returns [method, path, body|null, json?]
function run(string $name, int $total, int $concurrency, array $people, string $base, callable $make): array
{
    $only = getenv('ONLY');
    if ($only && ! array_filter(explode(',', $only), fn ($o) => str_starts_with($name, $o))) {
        return ['scenario' => $name, 'skipped' => true];
    }
    $total = max(1, (int) ceil($total / max(1, (int) (getenv('SCALE') ?: 1))));
    $concurrency = min($concurrency, (int) (getenv('MAXC') ?: $concurrency));
    $mh = curl_multi_init();
    $inFlight = [];
    $lat = [];
    $codes = [];
    $next = 0;
    $start = microtime(true);
    $add = function () use (&$next, $people, $base, $make, $mh, &$inFlight) {
        $p = $people[$next % count($people)];
        [$method, $path, $body, $kind] = $make($next, $p) + [2 => null, 3 => 'page'];
        $headers = ['X-CSRF-TOKEN: '.$p['csrf'], 'X-Requested-With: XMLHttpRequest'];
        $opts = [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 180, CURLOPT_COOKIEFILE => $p['jar']];
        if ($kind === 'json') {
            $headers[] = 'Accept: application/json';
            if ($body !== null) {
                $headers[] = 'Content-Type: application/json';
                $opts[CURLOPT_POSTFIELDS] = json_encode($body);
            }
        } elseif ($kind === 'multipart') {
            $headers[] = 'Accept: application/json';
            $opts[CURLOPT_POSTFIELDS] = $body;
        }
        $opts[CURLOPT_HTTPHEADER] = $headers;
        $ch = curl_init($base.$path);
        curl_setopt_array($ch, $opts);
        curl_multi_add_handle($mh, $ch);
        $inFlight[(int) $ch] = $ch;
        $next++;
    };
    while ($next < $total && count($inFlight) < $concurrency) {
        $add();
    }
    do {
        curl_multi_exec($mh, $running);
        curl_multi_select($mh, 0.05);
        while ($done = curl_multi_info_read($mh)) {
            $ch = $done['handle'];
            $info = curl_getinfo($ch);
            $lat[] = $info['total_time'] * 1000;
            $codes[$info['http_code']] = ($codes[$info['http_code']] ?? 0) + 1;
            curl_multi_remove_handle($mh, $ch);
            unset($inFlight[(int) $ch]);
            if ($next < $total) {
                $add();
            }
        }
    } while ($inFlight !== []);
    $elapsed = microtime(true) - $start;
    sort($lat);
    $pct = fn (float $p) => round($lat[max(0, (int) ceil($p / 100 * count($lat)) - 1)], 1);
    ksort($codes);
    $row = ['scenario' => $name, 'requests' => $total, 'concurrency' => $concurrency, 'p50_ms' => $pct(50), 'p95_ms' => $pct(95), 'p99_ms' => $pct(99), 'max_ms' => round(end($lat), 1), 'per_second' => round($total / $elapsed, 1), 'codes' => $codes];
    fwrite(STDERR, json_encode($row)."\n");

    return $row;
}

$s = $big['sheet'];
$t = $big['tab'];
$results = [];
$results[] = run('dashboard', 200, $concurrency, $people, $base, fn ($i) => ['GET', '/dashboard']);
$results[] = run('search', 200, $concurrency, $people, $base, fn ($i) => ['GET', '/search?q='.rawurlencode(['Budget', 'Sales', 'Row 77', 'Cape'][$i % 4]), null, 'json']);
$results[] = run('open: workbook page (100k cells)', 200, $concurrency, $people, $base, fn ($i) => ['GET', "/spreadsheets/$s"]);
$results[] = run('open: 100-row window', 400, $concurrency, $people, $base, function ($i) use ($s, $t) {
    $r = ($i * 211) % 9900;

    return ['GET', "/spreadsheets/$s/tabs/$t/cells?r1=$r&r2=".($r + 99), null, 'json'];
});
$results[] = run('edit: one plain cell', 300, $concurrency, $people, $base, fn ($i) => ['POST', "/spreadsheets/$s/tabs/$t/cells", ['version' => $version, 'edits' => [['row' => ($i * 37) % 10000, 'col' => 9, 'value' => "e$i"]]], 'json']);
$results[] = run('edit: cell the total depends on', 200, $concurrency, $people, $base, fn ($i) => ['POST', "/spreadsheets/$s/tabs/$t/cells", ['version' => $version, 'edits' => [['row' => ($i * 53) % 10000, 'col' => 2, 'value' => (string) ($i % 90)]]], 'json']);
$results[] = run('paste: 250 cells (50x5)', 60, $concurrency, $people, $base, function ($i) use ($version) {
    $r0 = ($i * 157) % 9900;
    $edits = [];
    for ($r = 0; $r < 50; $r++) {
        for ($c = 5; $c < 10; $c++) {
            $edits[] = ['row' => $r0 + $r, 'col' => $c, 'value' => "p$i-$r-$c"];
        }
    }

    return ['POST', "/spreadsheets/{$GLOBALS['s']}/tabs/{$GLOBALS['t']}/cells", ['version' => $version, 'edits' => $edits], 'json'];
});
$results[] = run('mixed: 30 people (70% read window, 20% edit, 10% dashboard)', 600, 30, $people, $base, function ($i) use ($s, $t, $version) {
    $roll = ($i * 7919) % 10;
    if ($roll < 7) {
        $r = ($i * 211) % 9900;

        return ['GET', "/spreadsheets/$s/tabs/$t/cells?r1=$r&r2=".($r + 99), null, 'json'];
    }
    if ($roll < 9) {
        return ['POST', "/spreadsheets/$s/tabs/$t/cells", ['version' => $version, 'edits' => [['row' => ($i * 37) % 10000, 'col' => 8, 'value' => "m$i"]]], 'json'];
    }

    return ['GET', '/dashboard'];
});
$importStart = microtime(true);
$results[] = run('import: 3,000-row CSV (18k cells), request only', 30, $concurrency, $people, $base, function ($i, $p) use ($seed, $csv) {
    $target = $seed['imports'][$p['email']];

    return ['POST', "/spreadsheets/{$target['sheet']}/import", ['file' => new CURLFile($csv, 'text/csv', 'ledger.csv'), 'sheet_tab_id' => $target['tab']], 'multipart'];
});
$results[] = ['scenario' => 'import: request phase wall time', 'seconds' => round(microtime(true) - $importStart, 1)];

file_put_contents($out, json_encode(['base' => $base, 'concurrency' => $concurrency, 'results' => $results], JSON_PRETTY_PRINT));
