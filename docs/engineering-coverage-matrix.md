# CET431 working security coverage matrix

This is an engineering matrix for the next development increment, not a final assessment. Course PDF, Phase 1 feedback and `Veloura-Final-Plan.html` were not present in the isolated workspace; this matrix uses the task checklist and current project source. Evidence marked historical is not a fresh result for this run.

| Topic / model | Implementation and code location | Evidence | Status and gap |
|---|---|---|---|
| Registration and email verification | `app/auth/register.php`, `app/auth/verification.php`, `app/auth/verify.php`, `app/auth/resend-verification.php`; `app/validation.php::appNormalizeEmail()` | Current `tests/phase5_authorization.php` covers email normalization; earlier Phase 4 token/cooldown results are historical | Source review only for account persistence. Email delivery is disabled and not tested. No password-reset flow found. |
| Password and login | `app/auth/login.php`, PHP password hash/verify, verification and active-account checks, `config/session.php` session establishment | Earlier session/security suites are historical | No authenticated HTTP regression in this run. |
| Admin/customer RBAC | `app/security/authorization.php::appAuthorizationAllowsAdminSection`, `appAuthorizationAllowsAdminAction`; `app/admin/helpers.php::adminRequireAccess` | Current Phase 5 authorization suite: 51/51 includes admin dismiss-action policy | No current MySQL role/status change tests. |
| Ownership and order policy (DAC/ABAC) | `appAuthorizationCustomerCanCancelOrder`, `appAuthorizationOrderCanBeCancelled`, `appAdminOrderTransitions`; `app/orders.php::cancelAppOrderWithinTransaction` | Current synthetic policy boundary tests; earlier DB cancellation tests are historical | Customer ownership and 24-hour boundary are represented. Concurrent effects need MySQL fixtures. |
| Sessions and revocation | `config/session.php`, login/logout, session versioning and Logout All | Earlier session suites: 52/52 and 40/40, historical | Current DB-backed session tests not run. |
| CSRF, validation, queries and encoding | Session/admin CSRF helpers, shared validation, prepared statements in page/action modules, contextual `htmlspecialchars`/`adminEscape` | Current token helper tests and source review; earlier suites historical | Full route and malformed-request HTTP checks blocked. |
| Cancellation confirmation | `public/profile.php`, `public/admin.php`, `app/admin/helpers.php`, `app/admin/actions.php`, `public/assets/js/session-security.js`, `public/assets/js/admin.js` | Current 12-assertion Node test double and 51-assertion PHP unit suite | No browser, JS-disabled HTTP, POST/303/GET or database-effects test. Existing cancellation transaction remains authoritative. |
| Catalogue | `public/products.php` uses parameterized filters and a fixed sort switch; `public/product-details.php` filters to active products | Static source review | Intermittent search timeout not reproduced; current HTTP blocked. |
| Cart and checkout | `public/cart.php`, `public/checkout.php`, `app/orders.php`; cart row and product/user rows are locked before order effects | Static source review; Phase 5 business suite 36/36 is historical | No current balance/stock/coupon tests. Checkout uses float-based monetary calculations and has no explicit retry-to-original-confirmation key. Assess with isolated tests before changing financial code. |
| Coupons and newsletter | `app/coupons.php`, `app/newsletter.php`; order-scoped redemption uniqueness in schema; newsletter subscription uses a transaction | Historical Phase 5 business suite; current email normalization unit | Current database tests blocked. No manual coupon was consumed. |
| Audit and financial changes | `app/admin/actions.php`, `app/admin/helpers.php`, `app/orders.php`; cancellation effects/audit share an order transaction | Historical rollback and cancellation assertions | Needs current isolated MySQL verification. |
| Security headers/CSP/routing | `app/security/headers.php`, `router.php`, `.htaccess`, `private-runtime/router.php` | Current 5 static router probes; prior HTTP CSP checks historical | No current HTTP headers because safe DB bootstrap is unavailable. Private router now fails closed instead of using primary config. |
| RBAC | Admin/customer roles and allowlisted server-side actions | Current authorization unit tests | Implemented in current architecture. |
| DAC | Customer order ownership checks; admin role owns administrative control | Current source and policy assertions | Partial. No object sharing model. |
| ABAC | Account eligibility, order state/payment state, customer cancellation age | Current synthetic boundary assertions | Implemented for the reviewed order policies; no broad attribute engine. |
| PBAC | No separate policy engine found | Source review | Not implemented; no current need established. |
| MAC | No classification labels or clearance levels found | Source review | Deferred; no requirement. |
| ReBAC | No sharing/delegated relationship model found | Source review | Deferred; no requirement. |
| Optional admin TOTP | No code added | Not applicable | Blocked until isolated DB credentials, verified backup/migration testing and a maintained Composer library are available. |
| Customer MFA | No code added | Not applicable | Deferred until admin TOTP is safely complete and opt-in requirements exist. |
| Passkeys/WebAuthn | No code added | Not applicable | Deferred: stable trusted origin and physical-device testing are absent. |
| Behavioral / Z-score | No code added | Not applicable | Deferred: consent, meaningful baseline, privacy and false-positive handling are absent. |
| Location/time risk | No code added | Not applicable | Deferred: no risk policy or reliable data source. |
| SAML | No code added | Not applicable | Deferred: no trusted institutional IdP or SSO requirement. |

## Current run identifiers

- `P5-UNIT-CURRENT`: 51/51 database-free PHP policy/payment/confirmation assertions.
- `P4-UNIT-CURRENT`: 8/8 with email delivery disabled.
- `ADMIN-DIALOG-NODE-CURRENT`: 12 assertions using local DOM test doubles; not a browser.
- `PRIMARY-ROUTER-CLI-CURRENT`: 5/5 static allowed/denied route probes; one database-backed root route was not verified because isolated DB settings are unavailable.

## Resume-from-5.6 diagnostics (2026-12-22)

- Checkpoint `recovery/phase5.6-through-6-verified-2026-12-22` still matches its 49-entry manifest. The active workspace has no drift against those checkpointed files before the resume increment.
- Isolation preflight: PHP/PDO/pdo_mysql available and MySQL80 running on local 3306; required process-scoped bootstrap paths and private settings are absent. The private DB loader pins `veloura_integration_test` and accepts only a settings path under `private-runtime` with literal host/username/password assignments. It now additionally rejects non-loopback host values before constructing PDO.
- The current status is not an application/database pass: `tools/isolated_preflight.php` safely exits 2 with `Database: NOT CHECKED` when no private settings path is provided. No database is contacted.
- Checkout idempotency is not claimed. Existing cart-row locking and deletion should block a duplicate against the same unchanged cart under InnoDB, but retry-to-original-confirmation and live concurrent behavior have not been proved. See `tests/checkout_idempotency_scenarios.md` for planned disposable-only cases.
- MFA remains deferred: no TOTP implementation, database settings, test-only backup or maintained TOTP package in an isolated Composer project is available. Existing login establishes the authenticated session immediately after password/account checks; pending MFA must be inserted before that call if implemented.
- The process on 8001 is `php`, but the document root cannot be safely confirmed from the available metadata. Do not attach to it or stop it automatically. The two previously persistent demo orders and all test database data remain untouched because no DB connection occurred.

## Integration patch reconciliation

A candidate test exposed an omitted shared validation helper: `app/validation.php::appNormalizeEmail()` was present in the isolated source but absent from the previous 49-path patch. A full tree comparison also found the new preflight tool absent from that patch. Both are added to `phase5.6-through-6-reconciled.patch`; the earlier patch/checkpoint remain preserved. A separate private primary `config/mailer.local.php` is excluded. Any source/feature parity claim must use the reconciled patch and a rerun of candidate tests.
