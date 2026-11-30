# Dot.Sheets documentation

Start here. Pages are grouped by who reads them; anything not listed is history and lives in [archive](archive/).

## Running production

- [deployment-cpanel.md](deployment-cpanel.md): how a release is built, checked and shipped (`deploy.yml`), and the
  other workflows.
- [deployment-runbook.md](deployment-runbook.md): the operations runbook. Health endpoints, logs, rollback, backups,
  dependency advisories and the settings only the owner can change.
- [load-testing.md](load-testing.md): the queued load-test harness (`scripts/run-load-test.sh`).
- [programme/EA8_MEASUREMENT.md](programme/EA8_MEASUREMENT.md): the concurrent HTTP measurement (`scripts/load-test/`),
  before and after EA-4, and what it changed.

## Using and extending the product

- [user-guide.md](user-guide.md): for people using Dot.Sheets.
- [developer-formula-extension.md](developer-formula-extension.md): adding a spreadsheet function.
- [`../DESIGN.md`](../DESIGN.md): the design system and the grid's interaction rules.

## Programme and audits

- [programme/ENTERPRISE_AUDIT.md](programme/ENTERPRISE_AUDIT.md) (on its own pull request until merged): the
  enterprise-readiness audit, its scorecard and the EA-1..EA-9 remediation plan and status.
- [programme/R35_AUDIT.md](programme/R35_AUDIT.md), [R35_PARITY.md](programme/R35_PARITY.md),
  [R35_READINESS.md](programme/R35_READINESS.md): the R-35 transformation that preceded it.

## History

- [archive](archive/): planning and progress documents from 2026 and the Redis, Horizon and Supervisor material for a
  setup production has never had.
