# Electronic service agreement — validation & security notes

Scope: the agreement between nexoryaTECH and a school (owner signs, superadmin countersigns), and the
per-school SMS switch. Code: `backend/app/Http/Controllers/Owner/AgreementController.php`,
`Superadmin/AgreementAdminController.php`, `app/Models/ServiceAgreement.php`,
`app/Services/Agreements/AgreementContract.php`, `frontend/src/views/subscription/AgreementView.vue`,
`frontend/src/views/superadmin/AgreementsView.vue`.

> The contract wording is a draft. A Tanzanian advocate must review it before it is relied on.

## Flow

1. Trial ends → owner picks package + period → reads agreement, terms, privacy → signs with their password (twice).
2. Status `submitted`; the platform's superadmins get one short SMS.
3. Superadmin reviews and **countersigns with their own password** (→ `accepted`) or rejects with a reason (→ `rejected`).
4. The owner can **print / save as PDF only after the countersignature exists**.
5. Superadmin activates the subscription after payment (→ `active`). Activation needs an accepted agreement unless the
   superadmin knowingly overrides it for a school that predates agreements (`skip_agreement`, written to the audit log).

## Controls

| Area | Control |
|---|---|
| Authentication | Sanctum session; owner routes need role `admin`, platform routes need `superadmin` (route middleware, not UI only). Other staff get 403. |
| Signature = identity re-proof | Signing and countersigning both require the signer's **own current password** (`Hash::check`). Owner must type it twice (`same:` rule). Wrong passwords are logged (user id, no secret) and return 422. |
| Brute force | `POST /agreement/sign` throttled 5/min, `POST …/accept` 10/min, plus the nginx `/api/` rate limit. Tested (6th wrong guess → 429). |
| Server-side pricing | The client never supplies a price. Amount = tier rate × enrolled students × months, computed from the database. Plan and months are whitelisted (`Rule::in`). Plans without a price, or zero students, are refused (422). |
| Integrity | The exact document text shown to the school is stored (`content`) with a SHA-256 hash. The school's signature is an HMAC (app key) over hash + signer + time + reference; the platform's countersignature is an HMAC bound to the school's signature. Any edit of the stored document or either signature is detected and shown to the superadmin (accept button disabled) and to the school (“does not match” banner). |
| Evidence | Signer name/email, time, IP and user agent (truncated to 255) are stored. Audit log entries for sign / accept / reject / activate (no passwords or hashes in the log). |
| Race conditions | Signing locks the school row, so a double click cannot create two agreements. A school with an open (`submitted`/`accepted`) agreement gets 409. Accept/reject re-reads the row under `lockForUpdate` and only moves from `submitted`, so two superadmins cannot both decide. |
| Print gate | `GET /agreement/signed-document` returns 409 `NOT_COUNTERSIGNED` unless the latest accepted/active agreement of **that** school has a countersignature. `accepted` without a countersignature, `rejected`, and another school's agreement do not unlock it. Only a 16-character fingerprint of each signature leaves the server, never the full hash. The print button is muted in the UI and `@media print` hides every other view. |
| Tenant isolation | Agreements live in the central DB keyed by `school_id`; the owner endpoints resolve the school from the tenancy context, never from a request parameter (no IDOR). Superadmin endpoints use route-model binding behind the superadmin guard. |
| Subscription wall | `api/agreement/*` is exempt from the expired-subscription block so a school with an ended trial can still reach it; every other route stays blocked. |
| Output encoding | All document and note text is rendered through Vue interpolation (escaped); no `v-html` is used for agreement content. |
| Mass assignment | Controllers pass explicit field lists; the model uses `$guarded = []` only because nothing user-supplied is ever passed to `create/fill` directly. |
| Secrets | Passwords are never stored or logged by this feature; the password fields are cleared in the UI after every attempt. Provider details come from env (`AGREEMENT_PROVIDER_*`), no secrets. |
| Company details | Name, address, phone, email, TIN and payment-due days are edited only by the superadmin (`PUT /superadmin/platform-settings`, superadmin guard, tested 401/403 for everyone else). Phone, email, TIN and days are format/range validated; unknown fields are ignored; empty values fall back to the `.env` defaults; every change is audit-logged (field names only). Signed agreements keep the text they were signed with. |
| SMS | Notifications use the platform's own account (`SmsService::platform()`), contain no signature material, and never block signing if sending fails. New schools send **no** SMS until the superadmin switches it on (`school_sms_settings`, default blocked). |

## Validation summary

- Sign: `plan` ∈ basic/pro/enterprise, `months` ∈ 1/3/6/12, `password` required, `password_confirmation` same, `accept_terms` and `accept_privacy` accepted.
- Accept: `password` required (own password), `note` ≤ 500 chars. Reject: `note` required, ≤ 500 chars.
- Activate: `skip_agreement` boolean; `AGREEMENT_REQUIRED` (422) when no accepted agreement and no override.

## Tests (Feature)

`AgreementAdminTest` (superadmin side, contract text, tamper detection, countersign password, SMS to owner, activation gate) and
`AgreementFlowTest` (real provisioned school database: pricing, wrong/mismatched password, role checks, duplicate signing,
rate limit, print gating across all states) plus `SchoolSmsServiceTest` (SMS default-off and backfill).

## Known limits / follow-ups

- Printing relies on the browser's print dialog; the server-side gate stops the signed copy being fetched early, but a browser
  cannot be stopped from printing a page the user already legitimately holds.
- This is an electronic signature by authenticated password re-entry with an audit trail; it is not a certified
  (PKI) qualified signature. Confirm with counsel that this meets the evidentiary standard you need.
- Company details (address, phone, TIN) are now set from *Platform Settings → Company Profile*; the `.env` values are only defaults.
- Kilakona sender ID must be registered before a school uses its own sender.
