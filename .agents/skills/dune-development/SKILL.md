---
name: dune-development
description: Apply Dune's Laravel architecture, ownership and testing rules.
---

## 1. Post-require bootstrap (`vendor/bin/dune`)

Read [adoption protocol](references/bootstrap-and-conversion.md).
1. Classify app, focused/modular package or monorepo; normalize config; snapshot routes before conversion.
2. Run `install --dry-run`, then `install`. Run `rules`, `inventory`, `doctor`; sync after Boost.
3. Preserve native Laravel providers; optionally preview/apply `scaffold:focused <src> <Name>` or `scaffold:feature <src> <Name>` and create development metadata.
4. Hard cutover; remove obsolete code, fix violations, test and sync on upgrades.

## 2. Agent-first decision rule

One canonical path; explicit resource ownership and honest evidence. Preserve behavior; follow `rules-and-remediation.md`. Run `inventory`, then `feature:context <repository-relative-feature-path>` to locate the exact owning feature and its public files. Run `diagnose --json` and `explain <diagnostic-id>`; honor remediation and preservation requirements. Filters never hide failures; blocked checks require repair.

## 3. Hard invariants

- **Locality**: `Api/` is public; use native Laravel models, services, container, events and providers in the owning feature. Directory names other than the feature/public boundary do not prescribe implementation. Existing durable write proof limitations are documented in the reference.
- **Ownership**: unique `table:<n>`/`store:<n>` resource lists in `feature.json`; confirmed foreign mutations block. Unknown targets remain visible, require behavioral evidence, and do not mandate rewriting native Laravel code. Dune checks direct architectural evidence, not Laravel's execution internals. No finding is not runtime proof.
- **Routes**: native Laravel registration; preserve route identity, middleware and authorization through consumer tests.
- **Hygiene**: no runtime Dune imports, additional suppressions, skips, legacy, compatibility shims, leftovers or backfills. Write source without narrative comments. Run the independent [no-comments review](references/rules-and-remediation.md#source-comment-review) on every source diff before handoff.

## 4. Gate & references

Run `vendor/bin/dune sync && vendor/bin/dune doctor && vendor/bin/dune ci`. Dune enforces PHPStan Level 8 with only `missingType.generics` ignored. Fix real type errors; run consumer-owned formatting/refactoring directly. Install Pest for reconciled test commands; Larastan is optional. Complete route comparison, maps/journeys and no-dev proof as applicable. Report unverified gates. References: `bootstrap-and-conversion.md`, `rules-and-remediation.md`, `verification-and-ci.md`.
