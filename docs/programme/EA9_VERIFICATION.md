# EA-9: independent verification of the Dot.Sheet enterprise-readiness findings

Verified 2026-11-30 against production commit `ef5086b` (the deploy log for run 46372322943 reports `Code: ef5086b (tested commit ef5086b; origin/main is ef5086b)`).

How it was checked:
- Code read at `ef5086b`.
- Full PHP suite run locally: 1,654 passed, 7 skipped.
- PHPStan level 5: no errors, 11 baseline entries.
- `composer audit --locked` and `npm audit` both report 0 advisories.
- CI and deploy logs read with `gh` (read-only).
- Live site: plain unauthenticated GET/HEAD requests to public addresses only.
- One local memory measurement of the import guard, in the scratchpad and outside the repository.

The original private notes were not available to the verifier. For S-01, S-03, S-06, S-08 and S-10, the verdict is based on what the code does today.

## 1. Findings

| ID | Sev | Status | Evidence today |
| --- | --- | --- | --- |
| S-01 | High | Fixed | Owner rights need current team membership (`app/Policies/SpreadsheetPolicy.php:94-103`). Workbooks are handed to the team owner on removal, leaving, InfoDot sync and account deletion (`app/Services/TeamDeparture.php:21-48`, `RemoveTeamMember.php:28`, `SyncTeamsFromInfoDot.php:195`, `DeleteUser.php:28-31`). A release migration covers people who left earlier (`2026_11_28_000001`). Tests: `TeamDepartureTest` (6). |
| S-02 | Medium | Partly fixed | Team workbooks pass to the team owner (`DeleteUser.php:28-31`). Comments and cell history are kept with the author cleared (`2026_11_28_000002`, nullOnDelete). Test: `test_deleting_a_member_keeps_the_company_workbooks_and_their_shared_comments_and_history`. Still open: `ai_prompts.user_id` still cascades (`2026_03_27_201223_create_ai_prompts_table.php:16`), so a person's questions on colleagues' workbooks are deleted with the account. |
| S-03 | Medium | Partly fixed | `app/Services/ImportGuard.php` caps unpacked size (64 MB), the number of archive entries and the first sheet's used area. It is called before every load (`WorkbookReader.php:56`, `SpreadsheetImportExportService.php:368`). Tests: `ImportGuardTest` (4). Still open: in a local test under a 128 MB limit, a file within every limit still exhausted memory on both import paths (detail private). |
| S-04 | Low | Fixed | The deploy pre-flight refuses to release unless `DOTSSO_ENABLED=true` and local sign-in is off. It runs before maintenance mode (`.github/workflows/deploy.yml:232-235`). Live: `/login` and `/forgot-password` redirect to `/sso/login`. Remaining gaps: `.env.production.example` still has no `DOTSSO_*` lines, and the smoke check still accepts a 200 on `/login` (see new finding N-2). |
| S-05 | Low | Fixed | The classic editor was removed in EA-6, so there are no non-audited sharing or restore paths. Grid sharing, protection, approval and restore routes are all mapped in `app/Http/Middleware/RecordWorkbookAction.php:22-48`. |
| S-06 | Low | Fixed | The classic editor and its presence feature were removed. The CSP is enforced on every page (`SecurityHeaders.php:41,72`). Live header: enforced CSP with `script-src-attr 'none'`. No `innerHTML`/`insertAdjacentHTML` remains in `resources/js`. |
| S-07 | Low | Fixed | laravel/framework 13.44.1 and symfony http-kernel 8.1.13 / mailer 8.1.12 / routing 8.1.12. `composer audit --locked`: no advisories. |
| S-08 | Low | Fixed | The import status answers only for the workbook's own batch (`SpreadsheetController.php:404-411`). Test: `test_an_import_status_answers_only_for_the_workbook_s_own_batch`. No other batch-status endpoint exists. |
| S-09 | Low | Partly fixed | Trusted hosts added (`bootstrap/app.php:24`). Test: `test_only_the_application_host_is_trusted`. Still open: the session payload is not encrypted (`config/session.php:50` defaults to false; `.env.example:44` sets false). |
| S-10 | Low | Partly fixed | Done: presence labels no longer carry emails (`routes/channels.php`); a viewer sees only their own AI questions (`GridAskController`, test `test_a_viewer_sees_only_their_own_questions_and_an_editor_sees_all`); an InfoDot-linked email can only change in InfoDot (test `test_an_infodot_linked_account_cannot_change_its_email_here`). Still open: one sharing reply still says more than it needs to (detail private), and a local, non-InfoDot account can still change its email without re-entering its password. |
| S-11 | Info | Open | `/auth/ecosystem` POST and GET are still routed (`routes/web.php:44-57`), beside OIDC. |
| O-01 | High | Fixed | The deploy forces `APP_ENV=production` (`deploy.yml:327-335`); the deploy log says `APP_ENV forced to production`. The live CSP on `/` carries no localhost sources. |
| F-01 | High | Fixed | The landing page no longer claims real-time, OCR, sentiment or presence (`welcome.blade.php`). Test: `test_the_landing_page_makes_no_claim_the_product_does_not_keep`. The live `/` contains none of those words. |
| F-02 | High | Fixed | The classic editor and its AI modals were removed (EA-6). Grid AI is gated on a real provider (`AiService::isLive`, used by `SheetAssistant.php:41` and `IdeaStarts.php:41`). |
| F-03 | Medium | Partly fixed | For OIDC sign-ins, a recent InfoDot sign-in now replaces the password for deletion and for ending other sessions (`app/Support/CentralReconfirm.php`, `Livewire/Profile/DeleteUserForm.php`), and the password and 2FA forms are hidden (`profile/show.blade.php:7-18`). Tests: `AccountDeletionTest` (10). Still open: the check reads the SSO session, not the account. People signed in through the legacy `/auth/ecosystem` launch (S-11) get no such session (`EcosystemAuthController.php:134-142`), so they still see password-only controls. |
| F-04 | Medium | Fixed | The deletion text now states exactly what goes and what stays (`profile/delete-user-form.blade.php:12`). |
| F-05 | Medium | Fixed | CI browser tests run with production's flag (off). The structure journeys run in a separate pass with it on (`ci.yml:186-197`). Run 46372304968: the production pass ran 171 tests and the flagged pass 2. |
| F-06 | Medium | Fixed | The classic editor was retired (EA-6). `/spreadsheets/{id}/classic` redirects to the grid (`SpreadsheetController.php:256-262`). Test: `test_the_retired_classic_editor_and_its_scripts_are_gone_from_the_grid_page`. |
| F-07 | Low | Fixed | `edit` authorises, then redirects to the grid (`SpreadsheetController.php:267-273`). Tests: `test_the_edit_address_opens_the_grid`; `ViewerRoleTest` now asserts a redirect or a refusal. |
| F-08 | Low | Fixed | The NLQ modal was removed with the classic editor. |
| U-01 | Medium | Fixed | The classic editor (stock gray/indigo) was removed; every workbook opens in the Dot Grid editor. |
| U-02 | Medium | Open | `welcome.blade.php` still uses its own palette (16 gold/paper colour literals) and the Unsplash photo hero (line 165). It has not been brought into the product design system. |
| U-03 | Low | Fixed | Removing access and lifting a protection now go through `editor.ask` (`resources/js/grid/sharing.js:198`, `protection.js`). |
| U-04 | Low | Fixed | The landing copy now says collaboration arrives "within seconds", which matches the editor. |
| A-01 | Medium | Partly fixed | The live region now reads each cell with its column and row headings, and a key description is attached (`grid.blade.php:194-195`, `main.js` say text). Still open: the grid is `role="application"` with drawn divs, with no grid/gridcell/columnheader semantics and no row or column counts. |
| A-02 | Medium | Fixed | axe-core is a pinned dev dependency, and the test fails on serious or critical findings (`tests/Browser/AccessibilityAuditTest.php:43,77-78`). CI run 46372304968 logged `AXE 0 findings` and a PASS. |
| A-03 | Medium | Fixed | `x-input` adds `aria-invalid` and `aria-describedby`; `x-input-error` carries the matching id (`components/input.blade.php`, `input-error.blade.php`). Tests: `AccessibleFormsTest` (3). Not checked in a screen reader. |
| A-04 | Low | Fixed | Ruled fields: 1.5 px border plus a 1.5 px shadow line in `--thread`, with a wash. `.sheet:focus-visible` is a 2 px `--thread` ring (`dot-chrome.css`, EA-5 diff). Contrast is quoted from code comments; not measured rendered. |
| A-05 | Low | Fixed | `.pick` and `.rule-list button` have `min-width`/`min-height` of 24px (`dot-chrome.css`), which overrides the 22 px size in `dot-grid.css:104,114`. |
| A-06 | Low | Open | Nearly every use of `--dot` is decorative. One is not: it draws the only outline of the "no colour" swatch control (`resources/css/dot-grid.css:88`), at about 2.25:1. |
| E-01 | High | Fixed | `integrations-deliver` is essential, so it runs in essential-only cron mode (`config/dot_cron.php:21`). Test: `test_notify_delivery_keeps_running_while_its_pruning_stays_paused`. Live `/ready`: outbox ok. |
| E-02 | High | Fixed | A bell notification centre with unread count, list, open (which marks it read) and mark-all-read (`components/notice-centre.blade.php`, included by `sheet-header.blade.php:94`, used by `dot-layout` and the grid; `NoticeController.php`). Daily `notices:prune` is essential. Tests: `test_the_notification_centre_lists_opens_and_clears_notices`, `test_old_notices_are_pruned`. |
| E-03 | Medium | Fixed | `app/Support/MailText.php` escapes Markdown and breaks bare domains. It is used in all notices and the team invitation. Test: `test_text_people_typed_never_becomes_a_link_in_an_email` (renders the HTML). |
| E-04 | Medium | Fixed | Mentions now escape LIKE wildcards, send once per person and are capped (`app/Services/SheetComments.php:116-126`). Test: `test_mentions_take_wildcards_literally_reach_each_person_once_and_are_capped`. |
| E-05 | Medium | Fixed | Notices are queued after commit with 3 tries (`Notifications/Concerns/QueuedNotice.php`). The team invitation is queued after commit (`InviteTeamMember.php:37-38`). Test: `test_every_notice_is_sent_by_the_queue_after_the_change_commits`. |
| E-06 | Medium | Fixed | When Notify gives up, the notice falls back to this app's mail (`app/Services/Integrations/Outbox.php:71-73,85-104`). Test: `test_when_notify_gives_up_the_person_still_gets_an_email`. |
| E-07 | Medium | Partly fixed | New notices: shared, access changed or removed, approval decided, team added/role/removed, password, 2FA, account deleted (`app/Services/AccountNotices.php`, `AppServiceProvider.php:52-56`). Still missing: approval withdrawn and new sign-in. |
| E-08 | Medium | Fixed | One notice per rule per change, giving the first cell and a "more" count (`app/Services/SheetWorkflows.php:29-66`). Test: `test_one_change_sends_one_workflow_notice_per_rule`. |
| E-09 | Medium | Fixed | The pre-flight refuses a `log`, `array` or empty mailer and a placeholder sender before maintenance mode (`deploy.yml:236-242`). Small gap: the sender pattern catches `example.com` and `example.org` but not the `your-domain.example` placeholder in `.env.production.example:45`. |
| E-10 | Low | Fixed | Collaboration and company email preferences are on the profile. Security mail is never optional (`QueuedNotice::respectingPreferences`, `EmailPreferencesForm`). Test: `test_optional_email_can_be_turned_off_but_security_email_cannot`. There is no one-click or List-Unsubscribe header. |
| E-11 | Low | Fixed | Mail tests now render HTML (escaping and links) and cover notice-link safety and the Notify failure fallback (`tests/Feature/EmailNotificationsTest.php`, 12 tests). |
| E-12 | Low | Open | Team-invitation links still use a signed route with no expiry (`vendor/laravel/jetstream/src/Mail/TeamInvitation.php:40`; `App\Models\TeamInvitation` adds no expiry). |
| E-13 | Low | Partly fixed | The workflow mail no longer includes the cell value. The mention mail still quotes the comment text (`MentionedInComment.php:59`), which the Notify path strips. The team invitation keeps framework wording ("Accept Invitation"). |
| E-14 | Low | Fixed | The Supervisor and Horizon examples were moved to `docs/archive/supervisor-examples`; `deploy/` no longer exists. |
| E-15 | Low | Owner | `dig`: `_dmarc.infodot.co.za` is `p=none` with no `rua`; SPF ends `~all`. Unchanged. |
| P-01 | High | Fixed | The database queue's `retry_after` is 960 s, above `WorkOutSheet`'s 900 s limit (`config/queue.php:45`; `app/Jobs/WorkOutSheet.php:18`, `ShouldBeUnique`). Test: `QueueTimingTest`. A host `.env` could still override `DB_QUEUE_RETRY_AFTER`; not checked by the deploy. |
| P-02 | Medium | Partly fixed | The list is capped at 200 workbooks with a "more" note (`SpreadsheetController.php:49,60-84`). Test: `test_the_list_loads_a_bounded_number_of_workbooks_and_says_so`. Still open: each listed workbook still gets four counts over all its cells, plus a max, on every load. Also see N-4. |
| P-03 | Medium | Partly fixed | The import and paste chunk jobs now upsert in batches of 500, with history in one insert (`BulkPasteChunkJob.php:107-121`, `ImportRowsChunkJob.php:113-126`). Still open: request-path paste, fill and replace (`CellWriter.php:44,180-186`) still make one Eloquent call plus one history row per cell. EA-8 made recalculation cheaper but not these writes. |
| P-04 | Medium | Partly fixed | Manual, approval and restore copies are refused above 60,000 cells (`SheetVersions.php:40`, `GridCopyController.php:42`, `WorkbookApprovals.php:132`). Test: `test_a_sheet_too_large_to_copy_safely_is_refused_not_run_out_of_memory`. Still open: manual and approval copies are never pruned, and the `prune-versions` job for automatic and safety copies is paused in production by essential-only cron mode (`config/dot_cron.php`). |
| P-05 | Medium | Partly fixed | A concurrent run was measured on a production-like copy, before and after the fixes (`docs/programme/EA8_MEASUREMENT.md`). The host itself got only a read-only latency sample; there is no concurrent measurement on the host (needs a staging subdomain, an owner task). |
| P-06 | Medium | Open | Long dependent chains are unchanged. EA-8 carries this forward as P-12. |
| P-07 | Low | Partly fixed | `sheet:prune-cell-history` exists and is scheduled weekly (`routes/console.php`). Test: `test_old_cell_history_is_pruned_but_each_cells_newest_row_stays`. Still open: it is not on the essential list, so it does not run while essential-only cron mode is on (the default, `config/dot_cron.php:8`). |
| P-08 | Low | Fixed | `resources/js/app.js` no longer imports Chart.js, Shepherd or the formula parser; the parser file was deleted. Echo and Pusher load only when a Reverb key is set at build time (`bootstrap.js`). |
| P-09 | Low | Fixed | Indexes on `spreadsheets(owner_id, updated_at)`, `spreadsheets(team_id, updated_at)` and `spreadsheet_user(user_id)` (`2026_11_28_000004`). Test: `test_the_reach_columns_are_indexed`. |
| P-10 | Low | Open | `.env.example` and `.env.production.example` still put sessions and cache in the database. EA-8 shows this causes errors under write-lock contention (see N-1). Moving them is an owner `.env` decision. |
| Q-01 | High | Partly fixed | One editor now: the classic editor and its inline write path are gone. Still open: the chunk jobs keep their own write, validation and history path beside `CellWriter`, and the load-test `SimulateSpreadsheetEditJob` writes cells directly too. |
| Q-02 | Medium | Open | `FormulaEvaluatorService` is still used by `SheetStructureService`, `SheetNames` and `OffsetImportRepair`, beside the PhpSpreadsheet engine. |
| Q-03 | Medium | Partly fixed | `ShowSpreadsheet` was deleted. `GridController` is 1,387 lines, `AiService` 825, `Recalculator` 810, and `grid/main.js` grew to 3,291. |
| Q-04 | Medium | Fixed | `PHASE_*`, `TASK_LIST` and `QUICKSTART` moved to `docs/archive/` with a README. `wiki.md:14-27` carries a dated correction box. |
| Q-05 | Medium | Open | There is no `app/Http/Requests`. Inline `validate`/`Validator::make` calls in `app/` now number 72. Three grid rule sets moved to `app/Http/Validation/GridRules.php`. |
| Q-06 | Low | Partly fixed | Still level 5 (`phpstan.neon.dist:6`). The baseline went from 16 to 11 entries; the analysis is clean. |
| Q-07 | Low | Fixed | `@hotwired/turbo` was removed from `package.json`. Echo and Pusher are lazy-loaded and dropped from the build without a Reverb key. |
| Q-08 | Low | Open | `app/` now has 36 broad `catch (Throwable)` blocks (12 `\Throwable`, 24 `Throwable`). There is no sign of a review pass. |
| Q-09 | Low | Open | `app/Jobs/SimulateSpreadsheetEditJob.php` and `app/Console/Commands/SpreadsheetLoadTestCommand.php` still ship in app code. The new harness is in `scripts/load-test/`. |
| O-01 | High | Fixed | Same entry as O-01 above, in the Security section. |
| O-02 | High | Owner | Not verifiable from code. `docs/deployment-runbook.md:83` still lists off-host storage, a passphrase and a restore drill as owner items. The `ops:backup` job is paused under essential-only mode. |
| O-03 | Low | Owner | Live: `/error_log` answers 403. The host files themselves cannot be seen from outside. |
| O-04 | Medium | Fixed | `composer audit --locked` and `npm audit --audit-level=high` are blocking jobs in the Quality gate (`ci.yml:206-247`). Run 46372304968 passed. |
| O-05 | Medium | Owner | Still noisy: 26 of the last 100 Scheduler Watchdog runs failed. The latest failure (46373335145) was a bot-protection 403 on all 3 attempts. A direct request from outside gets 200 from `/up/scheduler`. |
| O-06 | Medium | Owner | No error-tracking package in `composer.json`. |
| O-07 | Medium | Partly fixed | `.github/dependabot.yml` exists and Dependabot update PRs ran today. The repository settings via the API: vulnerability alerts answer 404 (off), and automated security fixes report `enabled: false`. Turning those on is an owner setting. |
| O-08 | Medium | Fixed | `docs/deployment-runbook.md` was rewritten for cron and the SQLite host, with no `config:cache` in its rollback. `deployment-cpanel.md` lists PHPStan in CI and the backup as paused. One stray line remains: the `config/dot_cron.php:5` comment still says to run `config:cache`. |
| O-09 | Low | Fixed | The deploy ships `github.sha` after an ancestor check on `origin/main` (`deploy.yml:259,282-284`). The log shows the tested commit equal to HEAD. |
| O-10 | Low | Fixed | The deploy switches `LOG_STACK` to daily (14 days) and compresses the old single log (`deploy.yml:337-346`). |
| O-11 | Low | Fixed | Live `/ready` returns only the status and per-check `ok` flags; counts and ages need the token (`ReadyController`). |
| O-12 | Low | Open | By design, unchanged: a failure after maintenance mode leaves the site down (`deploy.yml:219-221`). Recovery is a manual restore, now documented in the runbook. |
| O-13 | Low | Owner | Live: the app folder's `.env` and `.env.bak-secrets` answer 403, both from this machine and in the deploy probe of run 46372322943. Whether the files still exist on the host cannot be seen. |
| O-14 | Low | Partly fixed | Line coverage is measured (pcov) and printed but not gated. CI still runs one PHP version. |
| O-15 | Low | Fixed | Live `/.well-known/security.txt` returns 200 with Contact, Policy, Expires 2027-10-31 and Canonical. Test: `SecurityTxtTest` (fails once Expires passes). |

## 2. New findings

| ID | Sev | Finding |
| --- | --- | --- |
| N-1 | High | Under contention, a saved edit can still answer 500: the session and cache writes that follow it share SQLite's single write lock and fall outside the app's busy guard. The remediation itself reported this as "P-11" in `docs/programme/EA8_MEASUREMENT.md`, but it is not in the register. It was not independently reproduced here. Linked to P-10. |
| N-2 | Medium | The deploy's smoke check cannot tell the real app from a uniform page served in front of it. In deploy run 46363169052 (2026-11-30 06:09 UTC), the smoke check passed even though `/login` answered 200 instead of the central sign-in redirect and `POST /up` returned 12 KB instead of a small 405. In the same run, the app-folder probe reported every sensitive path as 200. One hour later (run 46372322943) the same probe got 403/404, and no App Folder Guard ran in between. The likely cause is a host bot-protection page answering 200 to everything, but an exposure in that hour cannot be excluded from outside. The owner should check the host access log for 06:00 to 07:30 UTC. The smoke check should require the central-sign-in redirect on `/login` now that the pre-flight enforces it. |
| N-3 | Low | With essential-only cron mode on (the default), every retention job added or relied on by the remediation is paused in production: cell-history prune, version prune, audit prune and outbox prune, along with backups. P-04 and P-07 are therefore only fixed in code. |
| N-4 | Low | The dashboard's 200-workbook cap is chosen by `spreadsheets.updated_at`, which a cell edit does not change (`SpreadsheetController.php:61-63`; the code's own comment at line 74 says so). Someone with more than 200 workbooks may not see one they edited today in the list; search still finds it. |
| N-5 | Low | `AiService::isLive()` counts the default `ollama` provider (localhost) as live without checking it can be reached (`AiService.php:614-621`). If the host `.env` leaves `AI_PROVIDER` unset, AI actions are offered and then fail. Owner check of the host `.env`. |

## 3. Counts

Unique IDs: 78. O-01 is counted once although the register lists it twice.

| Status | High | Medium | Low | Info | Total |
| --- | --- | --- | --- | --- | --- |
| Fixed | 7 | 15 | 21 | 0 | 43 |
| Partly fixed | 1 | 11 | 6 | 0 | 18 |
| Open | 0 | 4 | 6 | 1 | 11 |
| Owner | 1 | 2 | 3 | 0 | 6 |
| Not reproducible | 0 | 0 | 0 | 0 | 0 |
| **Total** | 9 | 32 | 36 | 1 | 78 |

New findings: 1 High, 1 Medium, 3 Low.

## 4. The remediation's response (not part of the independent verification)

- **N-1** is P-11 from the EA-8 report. EA-10 (`fix/ea-10-lock-contention`, after this) addresses it. Re-measured with
  the EA-8 harness under the same contention, the saved-edit 500s went from 12 to 0. Some saves are still answered 503
  "the sheet is busy", which is designed.
- **N-2**: during that deploy, at about 06:10 UTC and minutes after the runner's probe, the same app-folder paths
  were requested from outside GitHub. They answered 403 and 404, with the host's real error pages (1.2 KB to 40 KB),
  not the 12 KB page the runner received. That matches the runner being served the host's bot-protection page, the
  known false alarm. The smoke check still accepts a 200 on `/login`; making it require the central sign-in redirect
  is listed below.
- **Disagreements with the remediation's own claims** stand as the verifier wrote them. Where they differ, this
  report, not the "What it closed" column of section 6, is the record.
- **What is left**, in the brief's priority order:
  1. S-03: memory exhaustion on a crafted import within the guard's limits (High in practice on a 128 MB host).
  2. N-2 follow-up: the smoke check should require the sign-in redirect on `/login`.
  3. N-3: retention jobs paused by essential-only cron (owner's standing decision).
  4. The other Partly fixed and Open rows above.
  5. The owner rows.
