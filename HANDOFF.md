# iPromise — Current implementation handoff

The current product program is defined in [docs/ipromise/master-plan.md](docs/ipromise/master-plan.md). Read the applicable wave document, PR body, repository AGENTS.md and feature ownership manifest before editing. Historical uncommitted ship-session orchestration and temporary local paths are not current execution instructions.

## Execution

- Implement all authorized wave tasks in dependency order; use the PR ledger to resume without chat context.
- No compatibility aliases, obsolete implementations, migration backfills or destructive production resets. Edit existing creating migrations for existing tables. New migrations only for genuinely new tables.
- Preserve canonical money/quantity/commitment ledgers, exact calculations, immutable correction evidence and authorization boundaries. Guest acknowledgement does not authorize charges.
- Update the PR body with exact-head CI, remaining tasks and blockers. Do not mark a wave complete or merge until its own acceptance criteria are verified.
- [PR #20](https://github.com/AIArmada/promise/pull/20) and [W00–01 ledger](docs/ipromise/waves-00-01.md) are the current implementation entry point. Subsequent PRs #21–24 are listed in the master plan.

## Technical reference

- [Ledger and application specification](docs/ship-spec.md)
- [Staff administration specification](docs/filament-admin-spec.md)
- [Feature ownership and verification](app/Features/PromiseTracker/AGENTS.md)

Run the repository's CI checks against a disposable PostgreSQL 19 database; verify fresh migrate/seed, PHPStan, Pint, architecture checks, frontend build and full tests. Browser/usability, live-data safety and production readiness are separate gates. Do not assume old local or browser evidence proves current behavior.
