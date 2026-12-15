# Provider-disabled functionality

What works, and what is honestly unavailable, when external provider credentials are not configured. No disabled provider is simulated.

## Billing (`IPROMISE_BILLING_WEBHOOK_SECRET` unset)

- `POST /webhooks/billing` returns `503 billing_not_configured`; nothing is applied and no checkout or price is presented anywhere in the product.
- Entitlements default to Free. An operator can still assign a tier manually with `promise:set-entitlement` (validated, idempotent, activity-logged); expired or past-due paid tiers resolve back to Free and never lock out records, exports, sharing or acknowledgements.
- Profile settings show the current effective plan, its status and period end, and state plainly that paid plans are not yet purchasable while billing is unconfigured.

## Email (`MAIL_MAILER`, defaults to `log` outside production configuration)

- Without a configured SMTP/API mailer, mail is logged locally only; production email delivery (verification, trusted-contact codes, notifications) is an external launch gate. In-app notification centre remains available regardless.

## Payment rails and destination verification

- There is no DuitNow, bank-API or QR integration and no such certification is claimed. Payment destinations are reference data only.
- A workspace member may *attest* that they checked a destination with the party (`AttestPaymentDestination`, recorded as `attested_by`/`attested_at` with the note that attestation is not provider-verified). Attestation is self-attestation, never independent verification.
- Money movements reported by guests stay `reported` until confirmed through the manual reconciliation inbox; `external_verified` is never assigned without provider proof. Manual reconciliation works with no credentials.

## Product metrics and telemetry

- There is no outbound product-analytics/telemetry pipeline and nothing leaves the deployment. `ProductMetrics` is computed on read, scoped to the viewer's visible records, and shown only to profile updaters in profile settings.
- Metrics contain counts only: no amounts, titles, names, record IDs or other raw financial data (enforced by test).

## Native push / mobile apps

- The responsive web/PWA is the only delivery surface. OS push, biometrics enrolment and native share-sheet capture require a native app build and platform credentials; they are external gates, not stubbed in web code.

## Currencies and FX

- Supported currencies and minor-unit precision come from the canonical commerce-support catalogue (seeded into `currencies`); there is no second hardcoded list.
- Converted totals are display-only estimates from saved per-profile rates. Each converted source shows its rate source and as-of date; staleness is reported when a saved rate is older than 30 days, and is unknown (never implied fresh) when no rate exists or the source is already the target currency.
- Re-saving a rate for the same day replaces the current row but never erases evidence: the profile-locked write records the previous rate/source/date in the activity entry's `before` payload and the persisted values in `after`. Conversions read only the current row, so provenance is never ambiguous.
