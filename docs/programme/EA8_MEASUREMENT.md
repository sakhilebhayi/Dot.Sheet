# EA-8: concurrent measurement (2026-11-30)

Phase EA-8 of the enterprise-readiness plan, for finding P-05: nothing had been measured with several people at once,
and nothing before and after the EA-4 performance work.

## What was measured, and where

**Not on the production host.** The host is a shared cPanel account that serves every Dot platform and reached
100% CPU on 2026-11-27. A concurrent write test there would slow every platform for the length of the run. Creating a
staging subdomain is a cPanel change only the owner can make. So the load test ran on a production-like copy, and the
host got only a light, read-only latency sample from outside.

**The production-like copy** (`scripts/load-test/`):

- Same settings as the host `.env`: SQLite in WAL mode with `IMMEDIATE` transactions and a 5 s busy timeout. Sessions,
  cache and queue are all in that one SQLite file. `APP_ENV=production`, `APP_DEBUG=false`, PHP held to 128 MB,
  opcache on.
- Served by PHP's server with 8 worker processes. The queue worker ran throughout, as cron runs it on the host.
- Real HTTP: 30 people signed in through the login form, each with their own session and CSRF token.
- **Seed** (`seed.php`): one team of 30 people, 300 small workbooks (200 cells each), one 100,000-cell workbook
  (10 columns × 10,000 rows, a formula on every row and a `SUM` over all of them, as in the R-35 measurement), and an
  empty workbook per person for imports. Every run starts from the same pristine copy of the database.
- **Three builds:**
  - *before* EA-4: 1132dbe, as deployed on 2026-11-27.
  - *after* EA-4: 9037363, today's production.
  - *after + EA-8 fix*: this pull request.
- The machine is a laptop, not the host. The host is slower (see the last section). The shape of the numbers and the
  differences between builds are the result, not the absolute milliseconds.

## Results

10 requests in flight unless stated otherwise. Times are milliseconds end to end, measured at the client.

| Scenario | before EA-4 p50 / p95 / p99 | after EA-4 p50 / p95 / p99 | after + EA-8 fix p50 / p95 / p99 | Failures (before → after → fix) |
|---|---|---|---|---|
| Dashboard (300+ workbooks) | 218 / 412 / 437 | 180 / 343 / 389 | 154 / 303 / 310 | none |
| Search | 13 / 25 / 33 | 18 / 36 / 39 | 12 / 23 / 37 | none |
| Open the 100k-cell workbook (page) | 18 / 35 / 39 | 20 / 40 / 73 | 15 / 28 / 33 | none |
| Open: 100-row window of cells | 38 / 73 / 78 | 43 / 86 / 95 | 34 / 67 / 69 | none |
| Edit one plain cell | 128 / 1,501 / 2,746 | 168 / 1,446 / 2,344 | **67 / 579 / 1,396** | none |
| Edit a cell the 10,000-row total depends on | 1,689 / 8,297 / 12,210 | 1,991 / 8,056 / 10,461 | 1,461 / 7,053 / 10,167 | 27 → 22 → 23 of 200 |
| Paste 250 cells (50 × 5) | 9,603 / 15,237 / 20,301 | 9,650 / 19,459 / 21,737 | **1,470 / 3,702 / 4,768** | 43 → 41 → **0** of 60 |
| Mixed, 30 at once: 70% read, 20% edit, 10% dashboard | 333 / 627 / 1,098 | 329 / 630 / 1,063 | **163 / 296 / 353** | none |
| Import a 3,000-row CSV (18,000 cells): the request | 35 / 264 / 285 | 40 / 318 / 418 | 43 / 175 / 252 | none |
| Import: queue drained for 30 imports | 245 s | **63 s** | 64 s | none |

Throughput in the mixed scenario went from 78 to 157 requests a second with the fix. Plain edits went from 20 to 57 a
second.

**One person at a time** (write scenarios only, same workbook):

| Scenario | before EA-4 | after EA-4 | after + EA-8 fix |
|---|---|---|---|
| Edit one plain cell | 52 ms | 52 ms | **21 ms** |
| Edit a cell the total depends on | 336 ms | 333 ms | 301 ms |
| Paste 250 cells | 3,310 ms | 3,285 ms | **242 ms** |

### What EA-4 changed

- The import queue drained about four times faster: batched upserts in the chunk jobs.
- The dashboard's p95 dropped about 15–20%.
- Request-path writes did not change, because EA-4 did not touch them.

### What EA-8 found and fixed (this pull request)

1. **Every edited cell scanned the whole sheet.** On each write the engine checks whether the cell had spilled an
   answer: `max(row_index)` over the cells that came from it. SQLite answers a `max()` with a matching index by walking
   that index backwards. Here it picked the `(sheet_tab_id, row_index, col_index)` index, so on a sheet with no spill
   it read all 100,000 cells to find none: about 26 ms per edited cell. Writing the aggregate as `max(+row_index)` lets
   SQLite use the spill index instead, an index lookup that finds nothing at once. PostgreSQL reads `+x` as `x`.
2. **A paste of more than 200 cells worked out the whole sheet.** Past 200 written cells, the write marked the sheet
   stale and then rebuilt every formula on it, inside the request: 3.4 s on this workbook, during which no one else
   could save. Working out only the written cells and what reads them takes 0.8 s at 1,000 cells, or 1.4 s when every
   one feeds a total. So the limit is now 1,000 cells. Past it, the old full rebuild still happens; a test covers each
   side of the limit.

Together these took the 250-cell paste from 3.3 s to 0.24 s. Under load, they turned 41 failed pastes out of 60 into none.

### Still open

- **P-11 (High): a busy single workbook still turns some saves into errors.** Ten people at once each editing a cell
  that a 10,000-row `SUM` reads: each save works the `SUM` out again (about 300 ms), all behind SQLite's single write
  lock. When the queue for the lock passes the 5 s busy timeout, two things go wrong:
  - the save is refused with "The sheet is busy" (503), which is designed;
  - **or the save succeeds but the request then fails (500)** when Laravel writes the session or the cache to the same
    SQLite file after the response is built. Those writes are outside the app's busy guard.

  The person sees an error for a change that was saved. The queue worker's job pickup failed the same way twice.
  Options, in order of effect:
  - (a) move sessions and cache off the database file (`SESSION_DRIVER=file`, `CACHE_STORE=file`; a host `.env`
    change, so the owner's decision; the deploy now only warns about it);
  - (b) work out large ranges such as a whole-column `SUM` incrementally rather than in full;
  - (c) treat a lock timeout on the session or cache write as busy, not a 500.
  **EA-10 (2026-11-30) fixed the 500s.** The rate limiter lets a request through when it cannot count the hit, the
  database session handler retries a busy save and then skips it, and the work after a save (finishing a stale sheet,
  checking workflow rules) is guarded like the save itself. Same scenario, same harness, 10 at once:

  | Edit a cell the total depends on | p50 / p95 | 200 OK | 503 "busy" (designed) | 500 |
  |---|---|---|---|---|
  | EA-8 | 1,801 / 6,427 ms | 179 | 9 | **12** |
  | EA-10 | 1,681 / 7,537 ms | 187 | 13 | **0** |

  Pastes and the mixed load were unchanged (0 errors either way). What is left: ten people saving into the same
  sheet's 10,000-row total at once still wait, and some are told the sheet is busy (options a and b). The queue
  worker's job pickup still logs a lock timeout under this load; it retries on its own and no one sees it.
- **P-12 (Medium): a long chain of dependent formulas is still slow** (P-06 from the audit, unchanged by EA-8).

## The host, measured from outside

Read-only, 20 requests to each public address, one at a time, half a second apart, 2026-11-30 06:40 UTC. Times are
to the first byte. About 330 ms of each is the connection and TLS handshake from the measuring machine.

| Address | Answers | p50 | p95 |
|---|---|---|---|
| `/up` | 200 × 20 | 579 ms | 623 ms |
| `/ready` | 200 × 20 | 692 ms | 887 ms |
| `/login` | 302 × 20 | 579 ms | 648 ms |
| `/.well-known/security.txt` | 200 × 20 | 565 ms | 586 ms |

So the host spends about 250 ms even on `/up`, which does nothing. On the laptop the same route takes a few
milliseconds. The host's per-request overhead is the first thing to look at before any code: PHP start-up, opcache,
and the shared firewall in front of it. A concurrent test on the host itself needs a staging subdomain (owner, cPanel).
Once one exists, `scripts/load-test/` runs unchanged against it.

## Reproducing

```bash
# per build: a checkout with vendor/, a built public/build and the .env described above, then
php scripts/load-test/seed.php <checkout> <work>/<name>.pass > <work>/<name>.seed.json
cp <checkout>/database/load.sqlite <checkout>/database/load.pristine.sqlite
scripts/load-test/run.sh <work> <name> 8101
# one person at a time, writes only:
TAG=-c1 ONLY="edit,paste" SCALE=5 MAXC=1 scripts/load-test/run.sh <work> <name> 8101
```
