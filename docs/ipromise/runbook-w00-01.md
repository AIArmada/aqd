# W00–01 operations runbook and human verification protocols

Status: disposable-environment procedures. Nothing here authorizes production access, production data changes, or a production restore. Production verification remains an external gate (see the completion matrix in waves-00-01.md).

## 1. Disposable verification environment

Use a throwaway PostgreSQL 19 database that no other agent or service shares. Example with a local PostgreSQL 19 install:

```bash
export PGBIN=/usr/lib/postgresql/19/bin
$PGBIN/initdb -D /tmp/opencode/pg19-w00 -U postgres --auth=trust
$PGBIN/pg_ctl -D /tmp/opencode/pg19-w00 -o "-p 55499 -k /tmp/opencode" -l /tmp/opencode/pg19-w00.log start
psql -h 127.0.0.1 -p 55499 -U postgres -d postgres -c "CREATE DATABASE promise_w00_test;"

export DB_HOST=127.0.0.1 DB_PORT=55499 DB_DATABASE=promise_w00_test \
       DB_USERNAME=postgres DB_PASSWORD='' DB_CONNECTION=pgsql
```

Fresh-schema check (the only supported schema path; new tables get new creating migrations, existing tables are edited in their creating migration):

```bash
php artisan migrate:fresh --force
php artisan db:seed --class=ReferenceDataSeeder --force
php artisan db:seed --force   # roles/permissions and demo-independent defaults only
```

Full local gate, in order:

```bash
vendor/bin/pint --dirty --format agent
vendor/bin/rector process
vendor/bin/pint --dirty --format agent
vendor/bin/dune sync
vendor/bin/dune doctor
composer ci
npm run build
```

Record the exact head SHA, test/assertion counts, browser-case counts and any failure output in the PR body. A green run on a different head is not evidence for the pushed head; GitHub CI must pass on the exact pushed SHA.

Targeted suites for the completion-hardening changes:

```bash
php artisan test --compact tests/Feature/Promises/SubmissionIdempotencyTest.php
php artisan test --compact tests/Feature/Promises/ProfileExportTest.php tests/Unit/CsvRowWriterTest.php
php artisan test --compact tests/Feature/RestoreZipTest.php tests/Feature/Promises/EvidenceDisposalTest.php
php artisan test --compact tests/Feature/Parties/PartyStatementTest.php tests/Feature/CaseWorkspaceAccessTest.php
php artisan test --compact tests/Feature/Promises/ShareConsentTest.php tests/Feature/ChargesEngineTest.php tests/Unit/ChargeCalculatorTest.php
```

## 2. Deployment checklist (staging first; production requires separate authorization)

1. Confirm the exact head SHA is the CI-green commit; never deploy from a dirty or diverged checkout.
2. `composer install --no-dev --optimize-autoloader` from the committed `composer.lock` only. Do not run floating updates during deploy. Note: `aiarmada/addressing` is `dev-main` in `composer.json`; the lockfile pin (`5ebc0a1941d699499ffb2f851c851b93d576fe02` at time of writing) is the revision of record.
3. `npm ci && npm run build` so error pages and Livewire assets resolve the Vite manifest.
4. Back up before migrating: database dump plus the `private` storage disk (evidence files, queued exports, upload intents). Record backup timestamps and sizes; verify the dump restores into a scratch database before proceeding.
5. `php artisan migrate --force` (forward-only; there are no data backfills. A schema that cannot migrate forward is a release blocker, not a reason to add a compatibility shim).
6. `php artisan db:seed --class=ReferenceDataSeeder --force` if a fresh environment has no Addressing reference rows.
7. Clear caches (`php artisan optimize:clear`), then verify `php artisan schedule:list` shows: `charges:generate-due` and `reminders:send-due` daily 08:00; `support-access:expire`, `evidence:dispose-detached`, `evidence:reconcile-uploads`, `exports:expire` every minute.
8. Smoke checks on staging: sign in, open Today, create a small promise, record a payment, export CSV (sync), export ZIP, restore the ZIP into the same staging workspace account, confirm balances and one attachment byte-for-byte.
9. Rollback: restore the pre-deploy database backup and private disk snapshot; redeploy the previous lockfile HEAD. Code-only rollback without data restore is not safe after migrations.

## 3. Storage and scheduler operations

- Private disk layout: `attachments/{profile}/{uuid}/…` evidence files, `evidence-upload-intents/` markers, `exports/{expires}/{profile}/{uuid}.{csv,json}.export` queued bundles (plus `.failed` markers for oversized queued exports).
- `evidence:reconcile-uploads` (every minute): for each intent marker, deletes the referenced file only when no attachment row (including soft-deleted) references it, then deletes the marker. Live writers hold a PostgreSQL advisory lock per marker and are skipped, never raced.
- `evidence:dispose-detached` (every minute): deletes files listed in `evidence_disposals`; failed rows are retained and retried.
- `exports:expire` (every minute): deletes export directories whose expiry segment has passed, including failure markers.
- Manual reconciliation after an incident: run both evidence commands, then re-check `Storage::disk('private')->files('evidence-upload-intents')` is empty and no `attachments/` file lacks an attachment row. Never delete intent markers by hand while a writer may be active; stop writers first.
- Queued exports: a signed download URL is valid until its expiry (24h). After expiry the artifact is deleted and the download answers 404. An oversized queued export answers 422 with the localized too-large message. Membership/scope changes between queueing and download are rechecked at download time.

## 4. Backup and restore drill (disposable only)

1. In the disposable environment, seed a workspace with records, movements and one stored attachment.
2. Export ZIP from the profile page; save the file and its SHA-256.
3. Restore it as the same user (`Imports` → restore). Confirm: profile renamed with the restored suffix, balances equal by currency, instalment totals equal, attachment bytes identical, exactly one live upload-intent marker pointing at the restored file.
4. Failure drill: rebuild the ZIP with one stored byte flipped in the second attachment entry. Restore must reject with the invalid-archive message, create no new profile, leave no restored files under `attachments/` (source files untouched), and retain intent markers; after `evidence:reconcile-uploads` runs, markers are cleared.
5. Retry drill: restore the intact ZIP again; committed files from the first successful restore must still exist and be byte-identical.
6. Record commands, outputs and hashes in the drill log. A production restore drill requires separate authorization and a verified backup; it is not covered by this document.

## 5. Human usability and accessibility protocol (real people required)

Automated tests do not substitute for this protocol. Do not mark W00–01 accessibility/capture items complete from CI alone.

Participants: at least 5 per language track (EN, MS), including at least 2 participants over 65 or with low digital literacy per track. Use consenting participants only; never production accounts or real financial data — use the disposable environment with seeded test data.

Tasks (time each; <10s capture target applies to Task 1):

1. Capture: from Today, create a money promise (who, amount, direction) with no optional fields. Record time-to-first-record and errors.
2. Record a partial payment with a past date; correct it via void with a reason.
3. Switch profile language EN↔MS and repeat Task 1 labels check.
4. Find a record from People → statement; identify who owes what.
5. Export CSV and ZIP; restore the ZIP; verify the attachment opens.

Keyboard-only pass: complete Tasks 1–2 with Tab/Shift-Tab/Enter/Space only; confirm visible focus at every stop, skip-link reaches main content, loading is announced (polite live region), validation errors are associated with fields and reachable.

Screen-reader pass (one desktop SR + one mobile SR minimum): NVDA+Chrome or JAWS+Edge on Windows, VoiceOver+Safari on macOS/iOS, TalkBack+Chrome on Android. Verify: page titles, button labels (icon-only buttons named), loading announcement, error summaries, table headers in history/statements, dialog focus containment for confirmations.

Physical authenticator pass: enroll a hardware passkey (USB-C and NFC if available), sign in, pass password confirmation, remove the credential, confirm the removed credential is rejected, confirm a second credential still works. Record authenticator model, browser, OS and result per device; a virtual authenticator result does not satisfy this item.

Viewport/motion pass: 360px-wide viewport for Tasks 1–4; enable reduced motion at OS level and confirm no smooth-scroll/animation completes without user intent; confirm no horizontal scrolling at 320px.

Record per participant: date, language, device/browser/SR, task times, errors, verbatim issues. Attach the anonymized log to the PR; keep raw notes off production systems.

## 6. Retention-policy decision checklist (owner/legal — blocks production claims)

Decisions required before any production retention, backup-expiry or erasure claim:

- [ ] Retention periods (days) for: queued export artifacts and failure markers; detached-evidence disposal queue; evidence upload intents; support audit entries; account-deletion review records; API token hashes; activity/audit history.
- [ ] Backup retention and expiry per environment, including private-disk evidence backups and how expiry is proven.
- [ ] Historical actor UUID retention after consented account deletion: which record classes keep opaque IDs, for how long, under which lawful basis per jurisdiction.
- [ ] Erasure SLA and identity-verification standard for deletion requests beyond self-service.
- [ ] Export-artifact access logging retention and who may inspect download audit trails.
- [ ] Legal review of the correction/void history model (immutable facts vs erasure rights) in each launch jurisdiction.
- [ ] Trademark/domain clearance for the iPromise name and approval of the visual mark; registrar evidence filed.
- [ ] Data-processing agreements and subprocessors for hosting, storage, mail and queue providers.

Until each box has a named owner decision recorded outside this repo, describe retention operationally only ("expired artifacts are deleted by scheduled jobs"), never as a legal guarantee.
