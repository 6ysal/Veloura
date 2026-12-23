# Phase 4 security hardening evidence

## Scope and course alignment

This change adds server-side abuse controls, event accountability, response security headers, and protected routing. It supports CET431 topics including Authentication, Authorization, Least Privilege, Defense in Depth, Input Validation, secure session handling, and audit logging. It does not add a new authorization model or alter the database schema.

## Controls and expected behavior

- Login attempts are limited to 5 per account bucket and 30 per IP bucket in 15 minutes. Registration and verification requests use separate IP and normalized-email buckets. Buckets contain SHA-256 identifiers; raw email and verification tokens are never used as bucket values.
- Rate-limit records use the existing InnoDB `rate_limits` table. The counters are atomic MySQL upserts and expire as fixed windows. Successful authentication resets the account bucket.
- Security events record event type, severity, and an optional user ID only. Logging failures are suppressed with one generic server log message and do not expose internal database details to visitors.
- CSP disallows inline scripts and styles. Page CSS moved to external stylesheets; required Google Fonts styles, Google font files, and Unsplash imagery remain explicitly allowlisted. HSTS is emitted only when PHP sees HTTPS directly.
- `router.php` and `.htaccess` deny direct access to configuration, database, development, dependency, and private runtime paths while keeping the known public pages and authentication endpoints routable.
- The private demo router sets a process-local database bootstrap that selects only `veloura_integration_test`, and sets `VELOURA_DISABLE_EMAIL_DELIVERY=1` before dispatch. The mailer rejects sends when that flag is active.

## Verification evidence

- MySQL80 was already running with a listener on port 3306; no service configuration change or restart was needed. `PDO` and `pdo_mysql` were available. The local command sandbox could not query the Windows service/network directly, and earlier child test shells lacked the process-scoped `VELOURA_LOCAL_DB_SETTINGS` value. Elevated read-only diagnostics plus explicit per-process bootstrap variables resolved both issues. `SELECT DATABASE()` returned `veloura_integration_test` before test writes.
- Phase 4 unit checks: 8/8. Phase 4 MySQL rate-limit/security tests: 15/15. Extended Phase 4 policy, concurrency, cooldown, and token lifecycle tests: 65/65, including 12 concurrent counter workers.
- Phase 3 session-versioning tests: 52/52. Phase 3 logout-all tests: 40/40. Phase 3 HTTP regression suite: 21/21.
- Phase 4 HTTP suite: 46/46 (39 HTTP assertions plus 7 isolated rate-helper assertions). Checks covered login failure accounting and expiry, independent accounts, successful-login reset, registration/resend limits, security headers on normal/redirect/403/404 responses, strict CSP, and the external page stylesheet.
- Primary application `router.php` was probed separately: 5/5 allowed/denied route checks. The private wrapper was tested over HTTP and does not stand in for the primary router.
- PHP syntax checks passed for 27 changed PHP files, and `node --check` passed for 2 changed JavaScript files. The cumulative patch applied to a clean `d06f65f` baseline and reproduced all 35 changed files after normalizing CRLF/LF line endings.
- SMTP delivery remained disabled. No real email was sent. Existing synthetic demo accounts were preserved, and test-only rate rows and database fixtures were cleaned up.
- No primary application database, migration, SMTP delivery, or production user record was accessed or changed.

## Deployment plan (not executed)

1. Confirm a maintenance window and capture a verified, restorable backup of the existing application database.
2. Record the current deployment revision and keep a separate copy of configuration outside the patch. Never include local SMTP or database credentials in the patch.
3. Apply the existing security foundation migration only after validating its migration marker and the target table engines. Do not rerun an applied one-shot migration.
4. Apply the reviewed cumulative source patch and inspect the final diff before releasing traffic.
5. Preserve existing user rows, email verification state, account roles, and configured SMTP settings. No password reset or account conversion is required by this patch.
6. Run syntax checks, login lockout and expiry tests, email registration/resend/confirmation tests using a safe mail transport, session and authorization regressions, protected-path checks, CSP/header checks, and the existing browser demonstration.
7. If checks fail, restore the application files and database from the verified backup using the documented recovery procedure; do not manually reverse only part of a schema migration.

## Remaining manual verification

The isolated demonstration remains available at `http://127.0.0.1:8001/` with a dedicated session cookie and session directory. In a browser, check desktop and mobile layouts, the native logout-all dialog’s centering/focus/Escape behavior, local image fallbacks, Google Fonts and Unsplash loading, the administrator dashboard, and the browser console for CSP violations. Email verification UI can be inspected, but delivery is intentionally disabled in this demo.

## Phase 5.1 final integration evidence

Phase 5 authorization and business-logic details, policy assumptions, fresh regression results, HTTP checks, and manual demonstration steps are recorded in [`phase5-authorization-business-logic.md`](phase5-authorization-business-logic.md). The active isolated browser demonstration was synchronized from the reviewed source for 26 `app/` and `public/` files and their SHA-256 hashes matched. `browser-demo/config/database.php`, `private-runtime/router.php`, demo accounts, and SMTP isolation were preserved. The server was confirmed on `127.0.0.1:8001`; port 8000 and the primary project were not modified.
