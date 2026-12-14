# Agent Verification, Caching and Distributed CI Reference

## 1. Local & CI command flow

The authoritative post-require sequence and completion gate are in [bootstrap-and-conversion.md](bootstrap-and-conversion.md). Run after implementation changes and before declaring adoption complete:
```sh
vendor/bin/dune sync
vendor/bin/dune doctor
vendor/bin/dune ci
```
Consumer `composer test` is an intermediate development command; full adoption additionally requires applicable route comparisons, verification maps/journeys and clean no-dev runtime proof. Report unexecuted checks rather than claiming completion.

Gate conditions:
- Dune enforces PHPStan Level 8 with its only ignore entry `identifier: 'missingType.generics'` and `reportUnmatched: false` for that entry. It runs native rules and Dune ownership rules independently in each observed Composer context; missing source coverage blocks. Separate applications may share a namespace. Only additive `stubFiles`, `scanFiles` and explicit PHP-file `paths` are imported from native PHPStan configuration in the observed Composer context. Relative paths are resolved from the declaring configuration, with native `%currentWorkingDirectory%` and `%rootDir%` (the root PHPStan installation directory) supported. Missing, malformed, symlinked, outside-workspace or out-of-member local evidence fails; unsupported placeholders (including `%configDir%`) and glob expressions in imported entries fail with a literal-path remedy. After validating path syntax and workspace containment, generated `.dune/`, dependency, `.git` and `node_modules` configuration includes and supplemental analysis paths are intentionally skipped before regular-file and symlink validation; executable PHP includes are not executed. Outside-workspace paths always fail, even if they refer to a dependency. Explicit regular-file vendor stubs and scan files are allowed only within observed members and without symlink traversal. Directory entries in consumer `paths` do not replace canonical discovery. Consumer lower levels, baselines, excludes, ignores, services and certainty-policy settings cannot weaken the mandatory gate. Review the accuracy of stubs and sync after evidence declarations change. Scope is production PSR-4 roots and canonical auxiliary PHP source (not generated caches or the separate Pest suite). Use installed Larastan for Laravel-aware inference. Run consumer formatting/refactoring tools directly; install Pest for reconciled tests.
- Never hand-edit `.dune/phpstan.neon` or reserved `dune-development/` skill files; update via `vendor/bin/dune sync` (preview with `--dry-run`). Run `vendor/bin/dune sync && vendor/bin/dune doctor` after `php artisan boost:install` or `boost:update`.
- `vendor/bin/dune ci` runs Dune check and reconciled tests directly, then `cache:check` for every discovered application member. Consumer Composer scripts and CI workflows remain untouched; invoke the appropriate Dune commands from your own workflow. `doctor` also verifies the integrity of managed agent resources.

## 2. Laravel cache parity (`dune cache:check`)

Behavior & invariants:
- Isolates native Laravel `APP_ROUTES_CACHE`, `APP_CONFIG_CACHE`, `APP_SERVICES_CACHE`, and `APP_PACKAGES_CACHE` into a temporary `0700` directory without altering live caches.
- Runs `config:cache`; zero-route apps skip `route:cache`. Non-empty apps require a verified route cache artifact and `routesCached: true`.
- Resolves the HTTP kernel during artisan route capture so expanded middleware can be compared. Compare route identity, middleware order and multiplicity; unchanged empty middleware is valid. Verify authorization and behavior using consumer integration tests.
- Register console commands and schedules once through native Laravel mechanisms. When using feature-local console files, load them from an ordinary provider under `$this->app->runningInConsole()` or retain the application's existing registration. Non-static Artisan closure commands can bind `$this`. Verify command and schedule parity through native `php artisan optimize`.

## 3. Verification maps (`verify/feature-map/*.md` + `dune verify:map`)

Required file layout (non-`README.md` `*.md` files under `verify/feature-map/`, regular files only — symlinks rejected):
1. `## Sub-features` — nonempty text/list
2. `## How to get to it (user POV)` — nonempty user flow
3. `## Driving it with <harness>` — MUST begin with literal line `Preconditions:` followed by at least one instruction or fenced command block
4. `## Gotchas` — nonempty constraints/failure modes

The map must contain visible instructions rather than placeholders or comments. CommonMark parsing distinguishes headings from fenced code, comments and container blocks. Keep credentials out of evidence.

## 4. Verification harness (`verify/harness.json` + `dune verify:run <journey>`)

Required JSON schema:
```json
{
  "schema": 1,
  "journeys": {
    "example": {
      "launch": ["php", "verify/launch.php"],
      "doctor": ["php", "verify/doctor.php"],
      "drive": ["php", "verify/drive.php"],
      "evidence": ["php", "verify/evidence.php"],
      "cleanup": ["php", "verify/cleanup.php"],
      "artifacts": ["verify/evidence/example/proof.json"]
    }
  }
}
```
Execution invariants:
- Each step is a non-empty list of strings (literal argv array; no shell injection).
- Artifact paths must reside cleanly under `verify/evidence/<journey>/`; stale pre-existing artifacts fail BEFORE launch.
- `cleanup` always executes in `finally`; a cleanup failure never masks a primary step exception, and artifacts must survive `cleanup` non-empty and un-symlinked.
- Preview with `vendor/bin/dune verify:run <journey> --dry-run` before running.

## 5. Strict Pest inventory & distributed CI shards

Strict test enforcement (`vendor/bin/dune tests`):
- `phpunit.xml` / `phpunit.xml.dist` cannot declare `defaultTestSuite` or `<groups>` filters.
- Test impact analysis is explicitly disabled (`--no-tia`). Strict failure flags (`--fail-on-skipped --fail-on-incomplete --fail-on-risky --fail-on-empty-test-suite`) are always active.
- Every `*Test.php` in root/package `tests/` MUST be discovered by Pest, except pure abstract declaration-only `*Test.php` base classes (any concrete class or top-level Pest calls like `it()`/`test()` removes the exemption). Keep suites in `*Test.php` files; Pest 5.4 does not provide usable `.phpt` JUnit identities.
- Empty discovery fails (`Discovery selected no test identities.`).
- Worker parallelism: serial default; opt in via `DUNE_TEST_PROCESSES=auto` or a positive integer supported by PHP; worker capacity and isolation are consumer-owned.

Distributed shard pipeline (parent directories like `artifacts/` must exist):
1. Discovery job (full suite checkout):
   ```sh
   mkdir -p artifacts
   vendor/bin/dune tests:discover artifacts/discovery
   ```
   Produces `discovery.xml` + `metadata.json` (`root`, `files`, `identities`) and rejects empty/omitted test files immediately.
2. Each shard job `1/N` .. `N/N`:
   ```sh
   vendor/bin/dune tests:shard artifacts/discovery 1/4 artifacts/shard-1
   ```
   Produces `junit.xml` + `receipt.json` (`schema: 1`, `root`, `index`, `total`, `status`, `discovery` digest, `junit` SHA-256 digest). Choose `N` so every shard receives at least 1 test.
3. Reconcile job:
   ```sh
   vendor/bin/dune tests:reconcile artifacts/discovery artifacts/shard-1 artifacts/shard-2 ...
   ```
   Normalizes discovered and JUnit paths relative to discovery/shard checkout `root` (supporting separate CI runner checkout directories), requires complete shard set `1..N`, exit status `0`, exact SHA-256 digests, zero skipped/incomplete/risky cases, and exact 1:1 execution counts.
