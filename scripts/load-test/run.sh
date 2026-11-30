#!/usr/bin/env bash
# EA-8 load run (docs/programme/EA8_MEASUREMENT.md). Usage: run.sh <work dir> <name> <port>
# <work dir>/<name> is a checkout of this repository with vendor/, a built public/build, a production-like .env
# (see the report) and database/load.pristine.sqlite made by seed.php; <work dir>/<name>.seed.json and .pass are
# seed.php's output. Every run starts from the pristine copy. ONLY=<prefixes>, SCALE=<divisor>, MAXC=<n> and TAG
# narrow a run. Results land in <work dir>/<name>.results$TAG.json and <name>.load$TAG.log.
set -u
TOOLS="$(cd "$(dirname "$0")" && pwd)"; S="$(cd "$1" && pwd)"; V=$2; P=$3; APP="$S/$V"
cd "$APP"
pkill -f "127.0.0.1:$P" 2>/dev/null; sleep 1
rm -f database/load.sqlite-wal database/load.sqlite-shm; cp database/load.pristine.sqlite database/load.sqlite; rm -f storage/logs/laravel.log
INI="-d memory_limit=128M -d opcache.enable_cli=1 -d opcache.validate_timestamps=0"
php artisan route:cache -q; php artisan view:cache -q
(cd public && PHP_CLI_SERVER_WORKERS=8 exec php $INI -S 127.0.0.1:$P ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php > "$S/$V.server.log" 2>&1) &
SRV=$!
php $INI artisan queue:work --sleep=1 --tries=3 > "$S/$V.queue.log" 2>&1 &
Q=$!
for i in $(seq 1 30); do curl -sf -o /dev/null http://127.0.0.1:$P/up && break; sleep 1; done
php -d memory_limit=512M "$TOOLS/load.php" http://127.0.0.1:$P "$S/$V.seed.json" "$S/$V.pass" "$S/$V.results${TAG:-}.json" 10 2> "$S/$V.load${TAG:-}.log"
echo "load rc=$?"
# Imports finish in queued chunks: wait for the queue to drain and time it.
T0=$(date +%s); for i in $(seq 1 600); do N=$(sqlite3 database/load.sqlite "select count(*) from jobs"); [ "$N" = 0 ] && break; sleep 1; done
echo "queue drained after $(( $(date +%s) - T0 ))s; jobs left: $N; failed: $(sqlite3 database/load.sqlite 'select count(*) from failed_jobs')"
kill $Q 2>/dev/null; pkill -f "127.0.0.1:$P" 2>/dev/null; wait 2>/dev/null
echo "log errors:"; grep -oE "production\.ERROR: .{0,70}" storage/logs/laravel.log 2>/dev/null | sort | uniq -c | sort -rn | head -5
