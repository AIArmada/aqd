# PromiseTracker

This application currently has one owning capability: the promise ledger, including
party records, profiles, evidence, reminders, imports, support cases and staff actions.
They share the same profile/record aggregate, so they stay one feature until a real
public boundary is worth introducing.

## Where to work

| Change | Location |
| --- | --- |
| Records, guarantees, visibility, notes | `Actions/Records` |
| Obligations, statuses, charge terms, shares | `Actions/Obligations` |
| Money movements, instalments, offsets, voids | `Actions/Money` |
| Quantity returns and corrections | `Actions/Quantities` |
| Budget periods and repayment plans | `Actions/Plans` |
| CSV and profile-export imports | `Actions/Imports` |
| Consistent export snapshots | `Actions/Exports` |
| Record shares, disputes and guest responses | `Actions/Shares` |
| Structured proposals and counters | `Actions/Proposals`, `Persistence/ProposalLifecycle` |
| Trusted contacts and legacy handover | `Actions/Continuity` |
| Evidence attachments | `Actions/Evidence` |
| Parties, contacts, payment destinations | `Actions/Parties` |
| Profiles, members, invites, tokens, exchange rates | `Actions/Profiles` |
| Reminder scheduling and delivery | `Actions/Reminders` |
| Staff/support workflows | `Actions/Staff`, `Actions/Support` |
| Notification read state | `Actions/Notifications` |
| Authentication actions, logout | `Actions/Auth` |
| Shared action input DTOs | `Actions/Data`; feature-local DTOs may sit beside their action |
| Cross-cutting write helpers | `Persistence` |
| Reads, value objects, enums, queries | `Domain`, `Services` |
| HTTP, Livewire, Filament, commands, jobs | `EntryPoints`, `Commands`, `Jobs` |

Entrypoints adapt transport; concrete Actions implement local use cases.
Add Api contracts/values only when another feature needs a public boundary.
Read feature.json for durable resource ownership before changing writes.
Keep Models internal unless a real public boundary requires an explicit class-file export. The owning feature may mutate its declared resources using native Laravel behavior; resource ownership is not a per-class writer allowlist.
Register the native feature provider in bootstrap/providers.php. Load its route files through Laravel's loadRoutesFrom and register console commands when running in console. Dune metadata is not read at runtime. If overriding FeatureServiceProvider::boot(), call parent::boot().

Framework-managed tables (`sessions`, `cache`, `cache_locks`, `jobs`, `job_batches`,
`failed_jobs`, `password_reset_tokens`) are intentionally not owned here.
The native Laravel Passkeys model extension owns UUID-backed `passkeys` and retains the vendor authentication and credential lifecycle.
Spatie/Authz package tables are vendor-managed: staff role changes go through the
package `RoleAdministrationApi`, so `model_has_roles` has no application writer.

## Verification

Run `vendor/bin/pint && vendor/bin/rector process && vendor/bin/pint && vendor/bin/dune sync && vendor/bin/dune doctor && composer ci` in a disposable PostgreSQL 19 environment. Use canonical Dune verification, not the removed local architecture or type-check commands.
