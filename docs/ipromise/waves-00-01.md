# Wave 00–01 — Brand, trust and everyday experience
Depends on current main only. Master: docs/ipromise/master-plan.md.
## W00 tasks
- [x] Adopt iPromise in initial application config, env example, landing/legal copy and landing assertion (initial patch, not full brand audit).
- [ ] Sweep all user-visible surfaces including metadata, notifications, staff, export labels, localized copy, favicon/wordmark; keep internal domain names/routes/DB and existing visual mark until design approved; trademark/domain verification before public launch.
- [x] Correct current landing's privacy/continuity claims to match capability; don't imply future access without a mechanism.
- [x] Write targeted tests for recipient-facing direction in RecordShareView, default share expiry and recipient identity/scope, historical payment date in Show::recordPartial, netting direction (Ahmad owes profile 500 and profile owes Farid 500 -> Ahmad pays Farid only after consent), record visibility and profile owner access, scoped disputes and stale material changes.
- [x] Implement explicit Only me vs workspace/shared agreement access; audit list, exposure, plans, reminders, export, evidence, staff support, caching and API; prevent cross-tenant leaks, private data in notification/email preview.
- [x] Use named payer/payee, version immutable material terms and accepted snapshots, separate disputed/pending/confirmed/paused/settled lifecycle from verification; design recipient-bound expiring links and scoped disputes with full implementation in W03. No unverified material changes masquerade as accepted.
- [x] Add actual payment date input, local date validation, exact correction history; prevent incorrect netting and unauthorized cross-party transfer. Preserve exact money/quantity semantics.
- [x] Establish global core: country/locale/timezone/currency/precision, language fallbacks, independent ethical preferences, local adapters; document privacy/threat model and data migration safety; maintain PostgreSQL 19 and existing architecture enforcement.
## W01 tasks
- [x] Route signed-in home to Today dashboard, not record list; prioritize due actions, totals by currency, outstanding/uncertain/disputed, incoming proposals, returns and repayments, clear optional capacity; distinguish cash from receivable.
- [x] Mobile navigation Today/Promises/Add/People/Plan; desktop equivalent; move imports/FX/API tokens to secondary settings; keep accessible navigation, balance masking and privacy.
- [x] Goal-based onboarding: owe, owed, shared, items, family; skip all optional steps and get first meaningful record. Default Only me unless explicit workspace context/consent.
- [ ] Quick structured capture: direction, who, amount/item/commitment, optional date/note; templates for money, items, time, entrusted funds, commitments; type-safe progressive fields; preserve drafts, no forced setup. Target <10s in measured usability test.
- [x] Decompose Show.php and Blade into cohesive focused sections without duplicated actions; summary with primary Record payment/receive, Message, Resolve; expandable timeline/evidence/terms/instalments/shares/guarantors/advanced settings; complete existing feature parity and route tests.
- [x] Relationship workspace: gross payables/receivables, net difference not settlement, balances/uncertainty, outstanding promises, timeline, statement, payment/message action, private notes, search/filter.
- [ ] Empty/loading/error/retry states, keyboard/screen-reader, mobile viewport, reduced motion, bilingual copy; test common tasks with users incl elderly/low literacy.
## Acceptance
No wrong-direction or stale accepted agreements, cross-profile/owner privacy leaks, unconsented offsets or misleading claims; correct historical date and exact balance; supported product behavior uses only canonical routes/actions. First record and dashboard/relationship/detail flows work on phone and desktop in EN/MS; all tests and exact-head CI green, attach measurements not claims.
## Progress ledger
Implementation ledger (10 December 2026):
- 06791cbd: fresh PostgreSQL 19 schema, 293 tests / 1741 assertions, zero architecture violations, PHPStan/Pint/build passed. Five obsolete application migrations removed, surviving columns/constraints consolidated into their creating migrations.
- e4878f75: 293 tests / 1743 assertions; required share expiry, active-link scope, scoped disputes, no public evidence filenames, current-format export/restore.
- 8aa4bc31: 296 tests / 1758 assertions; iPromise branding, redacted reminder emails, people search, read-only viewer access and currency-specific net differences.
- b5cac9f2 through e0a1daeb: immutable full-material acknowledgement snapshots and hash, stale/replay rejection, named payer/payee, non-money and due-date details. Guest identity unverified.
- 80e53ab0: 297 tests / 1773 assertions; canonical record/evidence visibility queries, owner and staff exclusion for private records.
- [28c818df](https://github.com/AIArmada/promise/actions/runs/48386635114): 299 tests / 1794 assertions; private creator-scoped counterparty directory, separate namespaces and uniqueness, explicit visibility transitions, private contact details never published, relationship/API/export/support isolation and forged-ID tests.
- [e0bf411b](https://github.com/AIArmada/promise/actions/runs/48387665277): 299 tests / 1793 assertions; PostgreSQL 19 fresh migrate/seed, Pint, PHPStan, frontend build and zero architecture violations. Guest acknowledgement only records evidence and never authorizes charges. Removed superseded acceptance fields/UI/API paths; authenticated external-terms attestation is bound to the current charge terms hash. Restore does not transfer authority.
- eb7c68c7: canonical private-by-default creation in domain and database; API returns visibility. Initial CI exposed 13 old fixtures relying on missing creators or implicit shared parties. ed765c6 corrects the fixtures without weakening access policy.
- 466867ed: replace old acceptance notification class/category/settings with acknowledgement, explicitly unverified in EN/MS. No compatibility alias or data conversion.
- 6c5ffe3b: movement API checks record visibility before inspecting obligation type, with same-workspace owner privacy regression test. Verified in later exact-head runs recorded below.
- Remaining scope and current release gates are tracked in the PR #20 continuation ledger. No acceptance checkbox is completed solely on CI.
- Historical clean-cut blocker resolved: the additional application-owned Authz pivot migration was removed in 34d1a202; native definition and assignment lifecycle tests passed. Actual staging/production data status remains unverified. No reset/deployment or backfill authorized/executed.
- All unchecked tasks remain mandatory. #21–24 depend on #20 and remain implementation drafts; no premature merge. Exact-head verification and next actionable steps belong in the PR body.

## Verified implementation continuation (14 December 2026)

- [Exact-head baseline afa6524f](https://github.com/AIArmada/promise/actions/runs/49228050232): 400 PHP tests / 2649 assertions and four Chromium cases; private notes, account deletion review, departure, evidence disposal reconciliation, draft concurrency and bilingual capture/relationship acceptance.
- [00578a91](https://github.com/AIArmada/promise/actions/runs/49228985221): consensual workspace ownership transfer, prior credential revocation and former-owner private recovery; 402 tests / 2686 assertions.
- [c58c19b2](https://github.com/AIArmada/promise/actions/runs/49247295351): stale-owner and concurrent API authorization, owner cancellation of pending invitations through the same persistence path as staff; 404 tests / 2701 assertions.
- [9ec520a2](https://github.com/AIArmada/promise/actions/runs/49249662738): creator-private statement proposals and creator-only password-confirmed raw statement CSV export across departed workspaces, corrected currency-specific minor-unit conversion, incomplete estimate indication and bilingual currency comparisons. 407 tests / 2742 assertions, four browser cases and no-dev production boot passed.
- All historical alteration migrations including the extra Authz permission-pivot migration have been removed; canonical table-creating migrations now own the supported schema.
- Prior outstanding implementation is reconciled in the completion matrix below. Downstream waves remain dependent on W00–01 acceptance.

## Mandatory clean-cut gate (all waves, no exceptions)

- [ ] No backward compatibility: replace the superseded contract in the same change; no aliases, shims, dual reads/writes, old endpoints, old payload readers, version bridges, compatibility adapters or fallback branches for obsolete behavior. Update every caller, consumer, fixture and test to the canonical contract.
- [ ] No legacy and no leftovers: remove superseded classes, files, routes, views, assets, config/env keys, translations, jobs, commands, schema objects, dependencies, dead branches, stale docs and obsolete tests. One canonical implementation per responsibility; keep only currently supported product behavior, not its previous implementation.
- [ ] No backfill: existing-table schema changes belong directly in the original creating migration; consolidate historical alter/drop/rename/repair migrations into canonical creation definitions and delete obsolete migration files. Create new migrations only for genuinely new tables. No transitional schema, data conversion scripts, silent data repair or upgrade-only paths.
- [ ] Verify fresh PostgreSQL 19 migrate/seed and the complete exact-head CI; audit the resulting schema, source tree, callers, tests and documentation for obsolete names/paths and duplicate responsibilities. Record the actual removed paths and commands/results in the PR. A green CI alone is insufficient. Do not merge while any scoped violation remains.
- [ ] A clean cut does not authorize destruction of actual user records or production resets. Use disposable environments for fresh-schema verification; if deployment/data preservation conflicts with the clean-cut contract, disclose the blocker and keep the PR unmerged rather than adding a compatibility layer or backfill. Legitimate current-format user export/restore, immutable ledger corrections, business audit history, and the iPromise Legacy continuity feature are product functionality, not obsolete compatibility mechanisms.

This is a binding acceptance criterion for every PR in W00–11, not a final-wave cleanup task.

**Wave-specific audit:** The abandoned schema repair/backfill, returned-quantity removal and API-token abilities alteration migrations have been removed, with canonical schema definitions in their creating migrations. The Authz alteration migration is also removed; native package lifecycle tests replace the application-owned constraint contract. Verify actual deployment status before destructive operations. Remove superseded capture/detail/share implementations and stale branding; do not retain old routes or visibility contracts solely for compatibility.

## Completion matrix — 15 December 2026

| W00–01 scope | Implementation evidence | Verification |
| --- | --- | --- |
| Private/Shared, record scope, financial integrity and staff access | Canonical visibility queries, transactional record/party/reminder locks, expiry, scoped disputes, immutable snapshots, exact money and corrections | RecordVisibilityQueryTest, RecordWriteConcurrencyTest, PartyWriteConcurrencyTest, ReadSnapshotTest, OffsetObligationsTest, ShareConsentTest, StaffAdministrationSecurityTest, SupportAccessLifecycleTest |
| Account departure and deletion | Private closed-graph recovery, explicit historical retention consent, credential and link revocation, no deletion of another participant's protected history | AccountDeletionConcurrencyTest, AccountDeletionReviewTest, RetainedAttributionDeletionTest, PrivateRecoveryTest, WorkspaceOwnershipTest |
| Schema and framework | Authz canonical ownership, no extra permission-pivot migration; original creating migrations contain historical attribution contract; native Laravel APIs | DatabasePrecisionTest, CommerceNativeContractTest, PromiseArchitectureTest, fresh PostgreSQL 19 migration, dev-only Dune and production boot |
| Global foundation | Independent country/currency/timezone/locale, exact precision, EN/MS fallback and regional capability limits | ProfileSettingsTest, SetLocaleTest, MoneyTest, TranslationCatalogueTest, TranslationKeyCoverageTest, trust-model.md |
| Everyday UX | Today, goals, private-first capture, draft persistence, native mobile navigation, 7 cohesive detail concerns and 12 Blade sections, progressive details, People statements and notes, private repayment plans | TodayDashboardTest, WaveOneFoundationTest, PromisePartSelectionTest, PartyRichnessTest, PlansV2Test, bilingual desktop/mobile Chromium flows |

The original compound acceptance items for complete brand sweep, measured capture speed and broad accessibility remain unchecked where external evidence is unavailable. The implementation above is not a claim of independent audit, WCAG certification or production readiness. Required remaining verification: independent threat/authorization review; real-user capture timing and elderly/low-literacy usability; physical authenticator and screen-reader/device review; approved visual mark, trademark/domain clearance; jurisdiction-specific retention policy approval and actual data/deployment/storage/scheduler/backup/recovery verification. These requirements are retained, not waived or silently moved. W03 authenticated recipient-bound agreements and later-wave payment/continuity capabilities are not included in #20.
