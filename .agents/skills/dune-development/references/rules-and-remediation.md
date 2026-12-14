# Agent Rules and Remediation Reference

Run `vendor/bin/dune diagnose --json` for live findings, ownership context, permitted remediation and preservation requirements; use `vendor/bin/dune explain <diagnostic-id>` to inspect one finding. Run `vendor/bin/dune rules` for active rule descriptions and `vendor/bin/dune coverage` for full machine-readable limits. Never edit `.dune/*`, introduce additional suppressions beyond the managed `missingType.generics` exception, or add compatibility shims. Native PHPStan Level 8 failures must be fixed without changing legitimate Laravel behavior solely for inference.

## Agent-first remediation

Locate the exact owning feature and public surface with `inventory` and `feature:context`. Confirmed foreign mutations require correction through the existing owner's public API. Unknown target, operation or caller association evidence requires behavioral verification rather than a code rewrite. Never invent resource ownership, weaken behavior or suppress findings. Tool failures remain blocking. Preserve native Laravel contracts and avoid duplicate abstractions.

## Source comment review

Remove comments that narrate code, divide it with banners, preserve dead code or justify a workaround. Make behavior owned by the project clear through naming, types or a small design correction. Suppression directives still fall under `no-suppression`.

### Allowed exceptions

- Legal and license notices.
- PHPDoc that defines a public API contract or supplies type information used by static analysis.
- A non-obvious constraint imposed by Laravel, another dependency, the platform or a protocol. Verify it on the affected code path and keep only the detail needed to preserve the constraint.
- A reference to an issue or specification documenting a constraint the code cannot express. Verify that it applies to the current implementation.

### Independent review

1. Before handing off source changes, give an independent reviewer this policy and the requested scope. Use the diff against the base branch, including staged and unstaged work, when no narrower scope was requested. If independent review is unavailable, report it as pending.
2. The reviewer reports the file and line, the reason to remove or keep the comment, and evidence for each exception. For surprising local behavior, name the affected symbol and suggest the smallest change that makes the behavior explicit. The reviewer leaves implementation edits to the author.
3. The author verifies the findings, removes comments outside the allowed exceptions, and fixes accepted root causes while preserving behavior. Encode a claimed constraint in a type, test or runtime check when the work is authorized. Record unresolved constraints and report the removals, retained exceptions and verification at handoff.

## Native persistence decision

Declare logical resource names once per deployment domain. Preserve native model lifecycle, relationships, scopes, connection identity, transactions, locks, events and quiet methods. A focused root may use `feature.json` at its source root. An exported native model is not foreign write permission. Verify real database identity and prefixes, rollback, event vetoes, after-commit behavior and concurrency in consumer integration tests. Do not substitute manual queries for native Eloquent solely to satisfy the analyzer.

## Rule lookup and exact remediation

| Rule ID | Trigger condition | Required fix |
| --- | --- | --- |
| `development-only` | `aiarmada/dune` outside root `require-dev` (or transitive in `composer.lock`), or `AIArmada\Dune\*` imported/referenced in runtime or auxiliary files | Move `aiarmada/dune` to `require-dev`; remove all `AIArmada\Dune\*` imports/usages from app/package/config/bootstrap/routes/database files. |
| `namespace-path` | Class/interface/trait/enum FQCN does not match PSR-4 prefix + relative file path | Move file or fix `namespace` / declaration name to match PSR-4 layout. |
| `manifest` | Invalid feature metadata, resource or export declarations, or reference to missing feature | Correct the existing owning feature manifest. Native Laravel providers do not require a Dune-specific base, module file or prescribed boot body. |
| `feature-private` | Cross-feature private class reference without a public `Api/` path or explicit export | Use the owning public surface; preserve native Laravel types and registration. Export an intentionally public existing class rather than introducing a duplicate wrapper. |
| `architecture.dependency.unknown` | Local dependency context cannot be proven. | Verify actual Composer installation; do not guess an owner or rename valid namespaces. |
| `package-host` | Package production code imports host application classes | Depend on public package contracts and let the native Laravel host perform composition. |
| `no-suppression` | `@phpstan-ignore`, `@psalm-suppress`, `phpcs:ignore`, `@skip`, `@incomplete`, or Pest `->only()`, `->skip*()`, `->todo()`, `markTestSkipped()`, `markTestIncomplete()` | Fix the underlying type, rule, or test environment defect; remove unauthorized suppressions and skips. |
| `feature-map` | Missing/invalid `verify/feature-map/*.md` H2 sections (`Sub-features`, `How to get to it (user POV)`, `Driving it with <harness>`, `Gotchas`), empty/HTML-comment-only sections, missing `Preconditions:` + instructions, unclosed top-level code fences, or symlinks | Populate all four H2 sections cleanly; begin driving section with literal `Preconditions:` line followed by concrete instructions. See `verification-and-ci.md`. |
| `architecture.schemaMutation` | `Schema::*` / `SchemaBuilder` mutations or raw SQL DDL outside canonical `Migration` subclass files in `database/migrations/` or `Database/Migrations/` | Move DDL/schema changes into a canonical `class extends \Illuminate\Database\Migrations\Migration` file inside a migrations directory. Bare closures/non-`Migration` classes are NOT exempt. |
| `architecture.writeOwner.unknown` | A recognized mutation or full SQL execution has unresolved target or caller evidence | Verify actual behavior and deployment identity. Unknown alone does not block the structural gate or require a code rewrite. |
| `architecture.writeOwner` | Confirmed durable mutation of a resource owned by a different declared feature/member | Delegate through the owner's existing public entry surface; preserve transaction and authorization semantics. |

## Ownership evidence limitations

PHPDoc-only constant resource names are not runtime proof. The analyzer recognizes direct literal query-builder table targets with simple target-preserving predicates, named stores and disks, explicit fresh native model targets with a plain table declaration, and simple literal SQL INSERT/UPDATE/DELETE targets. A mutable model instance's declaration is a candidate, not confirmation of a foreign write. Explicitly selected connections, connection-instance receivers without proven default context, and native `Model::on()` with a selected connection remain unresolved even for same-feature writes. A native default connection call with no argument or a proven null argument is not an alternate connection. Custom model methods, traits, callbacks, scopes, pivots, runtime retargeting and arbitrary variable-held builder provenance are not fully interpreted. Recognized mutation sites with unresolved evidence remain unknown; ordinary preparation, callback construction and read fragments do not generate speculative ownership findings. No diagnostic is not proof of runtime safety. No model is required to be final, use a literal table, or remove native behavior for static analysis. Verify physical resource identity and opaque operations using consumer tests.

Use the existing public surface for confirmed foreign writes; keep native implementation unchanged for unknown evidence unless behavioral verification reveals an actual defect. Do not invent wrappers, manual persistence, or analyzer-specific code.
