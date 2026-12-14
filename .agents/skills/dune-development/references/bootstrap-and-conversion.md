# Agent Bootstrap and Conversion Protocol

This is the canonical post-require adoption protocol for human developers and coding agents. Execute it immediately after adding `aiarmada/dune` to root `require-dev`, before implementing features or declaring adoption complete.

**First discovery:** Composer require alone does not install Dune configuration or publish agent instructions. With the default Composer vendor directory, read `vendor/aiarmada/dune/resources/boost/skills/dune-development/SKILL.md` and this bundled reference directly. When working on Dune itself, use the corresponding `resources/boost/` source files. After installation, use the published `.agents/skills/dune-development/` copies (or your configured agent destination). No Laravel Boost, Composer post-install hook, or bootable Artisan app is required for native publishing.

## Required sequence

1. Classify the repository and normalize its Composer, CI and test layout (sections 1–2). For an existing project, record a clean Git baseline and, for a Laravel host, capture the existing route snapshot before changing runtime code (section 5).
2. Preview and execute Dune installation, then read the published skill and its references; inspect rules, inventory and doctor (section 3).
3. Optionally preview and apply applicable native scaffolds, wire providers and create manifests (section 4). For existing repositories, migrate capabilities and delete superseded implementations (section 5).
4. Fix confirmed violations at their root cause and verify unknown evidence; never introduce suppressions, duplicate runtime paths, backfills or compatibility shims. Add meaningful tests and applicable verification maps and journeys.
5. Run the full completion gate (section 6), verify production without development dependencies, and commit the generated resources with the implementation. Do not stop at successful installation, a passing static check or a consumer's `composer test` alone.

For updates to an already adopted project, read the updated bundled skill, preview and run `vendor/bin/dune sync`, resolve new diagnostics, and run the same completion gate. Do not reinstall duplicate agents or keep obsolete templates.

## 1. Repository classification matrix

| Signal | Repo type | Dune installation location | Scaffold strategy | CI ownership |
| --- | --- | --- | --- | --- |
| Root `artisan` regular PHP file | Laravel application | Root | `scaffold:feature app <Name>` | Consumer-owned services and `cache:check` |
| No `artisan`, or `artisan` symlink -> `vendor/bin/testbench` (non-modular) | Focused package | Package root | `scaffold:focused <src> <Name>` | Consumer-owned |
| Modular package (multiple capabilities / features) | Modular package | Package root | `scaffold:feature <src> <Name>` | Consumer-owned |
| Root Composer + `packages/*/composer.json` (plus optional `extra.dune.workspace.members`) | Composer monorepo | Root only | `scaffold:feature <actual-source-root> <Name>` | Consumer-owned |

Never install Dune inside sub-packages of a monorepo; install once at the root. Never replace a Testbench symlink with a fake `artisan` file.

## 2. Pre-install `composer.json` and layout checks

Before running `vendor/bin/dune install`:
1. Check `autoload.psr-4`:
   - Every namespace prefix MUST end with `\\` (canonical escaped `\\` in JSON).
   - No overlapping source directories; no duplicate namespaces within one possible Composer dependency context. Independent applications may share native namespaces in separate installations.
   - Move any test namespaces (`Tests\`, `*\Tests\`, paths under `tests/`) from `autoload` to `autoload-dev`.
   - Keep `autoload.files` inside scanned PSR-4 source roots. Keep `autoload.classmap` inside scanned PSR-4 roots and free of non-`.php` executable extensions (`.inc`, `.hh`, etc.) and `.blade.php`.
   - Only canonical database mappings belong under `Database\Factories\` -> `database/factories/` and `Database\Seeders\` -> `database/seeders/`.
2. Check symlinks: Dune fails closed if any PSR-4 root, auxiliary path, manifest, source file, or `.dune/*` config is a symlink.
3. Monorepo nested Laravel host (optional):
   ```json
   {
     "extra": {
       "dune": {
         "workspace": {"members": ["demo"]}
       }
     }
   }
   ```
   - `extra.dune.workspace.members` host directory must contain its own `composer.json` (with its own PSR-4 mappings) and real `artisan` file. Include its tests in root `phpunit.xml`.
   - Configure your own CI workflow and root Composer scripts; installation does not edit them.
4. PHPUnit configuration (`phpunit.xml` or `phpunit.xml.dist`):
   - Remove `defaultTestSuite` and `<groups>` filters.
   - For Laravel / Testbench CI, configure isolated disposable test services, database targets and application keys in your consumer-owned workflow. Verify the required database version and connection before destructive tests.
5. Prepare test services and any custom setup directly in the consumer workflow. Dune does not wrap consumer preparation scripts.

## 3. Initial setup sequence & agent resource sync

Run in order, after configuration normalization and any pre-conversion route snapshot:
```sh
vendor/bin/dune install --dry-run
vendor/bin/dune install
```
Read the published `.agents/skills/dune-development/SKILL.md` and all three references before making runtime changes.
Native agent-resource publishing runs automatically inside `install` / `sync`:
- Always manages `<!-- dune:guidelines:start -->` ... `<!-- dune:guidelines:end -->` in `AGENTS.md` and `.agents/skills/dune-development/` (`SKILL.md` + `references/*.md`), preserving consumer text and unrelated skills.
- Optional `extra.dune.agents` in root `composer.json` (array of `"claude_code"`, `"cursor"`, `"copilot"`) or supported agents in `boost.json` adds `CLAUDE.md`, `.claude/skills/`, `.cursor/skills/`, `.github/skills/`. Deselecting removes obsolete Dune blocks/directories without deleting consumer instructions.
- Never place unowned files or symlinks inside selected/reserved `dune-development/` or `references/` paths (`doctor`/`sync`/`ci` fail closed).

Then inspect:
```sh
vendor/bin/dune rules
vendor/bin/dune inventory
vendor/bin/dune doctor
```
If optional `laravel/boost` is installed in a Laravel app, publish Boost assets with default destinations and immediately reconcile with Dune (never customize Boost paths for Dune resources; delete stale manual generic copies):
```sh
APP_ENV=local APP_DEBUG=true php artisan boost:install --guidelines --skills --no-interaction
vendor/bin/dune sync
vendor/bin/dune doctor
```

## 4. Scaffolding and wiring runtime components

Scaffolding is optional. Preserve native consumer providers and code. Preview without the apply flag and inspect any collisions before generating files.

- Laravel app: optionally use `vendor/bin/dune scaffold:feature app <Name> --apply`. Register feature providers through `bootstrap/providers.php` or an existing application provider. Preserve host safeguards such as production destructive-command protection in the consumer provider.
- Focused package: optionally use `vendor/bin/dune scaffold:focused <source-root> <Name> --apply`. Use Composer Laravel discovery where appropriate.
- Modular package: optionally use `vendor/bin/dune scaffold:feature <source-root> <Name> --apply`. Register the feature provider from the package's existing native provider. Use native container bindings, tags, events and configuration for extension composition.
- Feature manifests are development metadata. Runtime boot, routing, caching, migrations and package discovery must not read them or depend on Dune. Do not generate a custom runtime framework or replace existing differing files. Verify native route parity and consumer behavior.

## 5. Hard-cutover migration procedure (existing projects)

Do NOT create compatibility shims, legacy aliases, or dual code paths:
1. Pin git baseline, require `aiarmada/dune` in root `--dev` (configuring `extra.dune.workspace.members` first in nested-host monorepos), and snapshot current routes (`Laravel` app):
   ```sh
   composer config repositories.dune vcs https://github.com/AIArmada/dune
   composer require aiarmada/dune:dev-main --dev
   vendor/bin/dune routes:snapshot > /tmp/routes-before.json
   ```
2. Complete sections 1–3 in order, then scaffold and wire runtime components as specified in section 4.
3. Create/fix `feature.json` manifests first (catalog errors block PHPStan and AST checks): fix duplicate resource claims, invalid list-based resource declarations, invalid public exports, unknown top-level keys, and duplicate JSON keys.
4. Migrate one capability at a time:
   - Establish the owning feature's public `Api/` or declare exact feature-relative PHP class files in `exports`; preserve native Laravel contracts. Public access does not authorize foreign writes.
   - Keep native external I/O and dependency injection in their appropriate existing locations; enforce proven feature boundaries, not directory-based SDK restrictions.
   - Keep writes in their owning feature using native Eloquent, query builders, stores and services. Preserve transaction placement, connection identity, rollback, model overrides and guards. Correct confirmed foreign writes; verify unresolved targets with real tests. No mandatory writer directory, final model or manual SQL conversion.
   - Preserve native HTTP and console registration and authorization; use runtime route comparison and consumer tests.
   - Delete superseded legacy classes/files and obsolete generic guidelines immediately.
5. Verify parity and clean no-dev runtime:
   ```sh
   vendor/bin/dune routes:snapshot > /tmp/routes-after.json
   vendor/bin/dune routes:compare /tmp/routes-before.json /tmp/routes-after.json
   vendor/bin/dune cache:check
   ```
   Complete the full gate in section 6 before final handoff.

## 6. Mandatory completion gate

From the consumer repository root, with the project's disposable test services configured, run:

```sh
vendor/bin/dune sync
vendor/bin/dune doctor
vendor/bin/dune ci
```

Install Pest explicitly for reconciled tests; optional Larastan supports Laravel inference. Dune enforces native PHPStan Level 8 in each observed Composer context with only `missingType.generics` ignored; do not lower levels, add ignores, exclude sources or rely on consumer baselines. Run consumer-owned formatting and refactoring directly.

`vendor/bin/dune ci` runs the mandatory static and full strict test gates and Laravel cache parity where applicable. `composer test` is useful during development, but is not the complete adoption gate. For external distributed CI, also require all shard receipts to reconcile against the full discovered inventory. Run applicable `verify:map` and `verify:run <journey>` checks and compare pre/post migration route snapshots where a Laravel host exists. Route parity alone is not behavioral proof.

Verify a clean, isolated production installation with `composer install --no-dev --optimize-autoloader --classmap-authoritative` and exercise the application's boot/cache commands or the package's relevant consumer integration; Dune must not be required at runtime. Review and commit generated development configuration, agent resources, native providers, feature manifests and tests. Report actual command results and any unverified gates; do not claim completion on skipped, failed, incomplete or unexecuted verification.
