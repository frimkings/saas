# Security assessment: Nexus App, 6 December 2026

Scope: the code on branch `fix/old-balance-receipts`, including uncommitted work. The work had four parts: the full automated test suite, dependency advisories, a manual code review, and probes against a local server on `127.0.0.1:8899`. **The live hosted site was not tested.** Its settings (debug, cookies, HTTPS) were judged only from the code.

## Summary

| # | Finding | Severity | Status |
|---|---------|----------|--------|
| 1 | A hosted clinic owner can download the backup of the **whole server** (every clinic) | **Critical** | **Fixed** (SecurityReviewTest) |
| 2 | Any staff member (e.g. a cashier) can open any patient's clinical documents by ID | **High** | **Fixed** (SecurityReviewTest) |
| 3 | Stored XSS: a supplier name runs as a script on the Purchase Orders page | **High** | **Fixed** (SecurityReviewTest) |
| 4 | Outdated Laravel / Symfony / CommonMark with published advisories (1 critical, 4 high) | **High** | **Fixed** (Laravel 13.45.0, Symfony 7.4.25; `composer audit` clean) |
| 5 | Old production DB password in git history, and the live DB is on a **public** address | **Critical** | **Owner action**: steps below |
| 6 | CSV exports open to formula injection (most exports, not the Patients one) | Medium | **Fixed** (`App\Support\Csv`, CsvSafetyTest) |
| 7 | Missing HTTPS-hardening headers (CSP, HSTS) and a PHP version leak | Medium | **Fixed** (SecurityHeadersTest, checked in browser) |
| 8 | Two test failures: a schedule clash and a time-of-day-dependent test | Low | Open |
| 9 | `moment` npm advisory (path traversal via locale name) | Low | **Fixed** (moment 2.31.0) |

## Test suite

`vendor/bin/phpunit`: **1,533 tests, 28,102 assertions, 2 failures.** The full run took about 75 minutes.

1. `HostedScheduleTest::test_hosted_default_runs_routine_tasks_7_to_18_and_sunday_once_at_18`: **real conflict.** In `app/Console/Kernel.php:122`, `owner:send-summaries` runs at 19:00 (the latest hour an owner can pick for a report, `OwnerReportSchedule::LAST_HOUR`). That breaks the hosted rule that nothing wakes the app after 18:59, which keeps the night-sleep savings. Choose one: cap owner reports at 6 PM, or allow 19:00 in the test and accept the cost.
2. `SubscriptionLockTest::test_no_grace_rule_reminds_five_days_out_then_shuts_staff_out_at_expiry`: **the test is flaky; the app is not at fault.** The test sets expiry to "5 days from now at 12:00". Run before noon, that is more than 5 × 24 h away, so no reminder shows yet. It passes in the afternoon. Fix the test to use `now()->addDays(5)` without `setTime(12, 0)`.

## Findings

### 1. Whole-server backup downloadable by any hosted clinic owner (Critical)

`routes/web.php`, route `admin.backup.download` (`admin/backups/download/{filename}`).

The *page* `admin/backups` carries the `tenant.backup-access` middleware, which refuses full installation backups on hosted clinics. The *download route* does not. It only checks `system.manage` (every Super Admin has it) and `feature:manual_backup`. The `backups` disk (`storage/app/backups`) holds dumps of the whole installation, not one clinic's. The file name is `base64("<AppName>/<date>.zip|sql")`, so an attacker can guess it.

**Proof:** with tenancy on and `APP_ENV=production`, a clinic Super Admin requested `base64("Nexus/2026-12-06.sql")` and got **HTTP 200** with the dump.

**Impact:** whether it can be exploited depends on whether backups are written to that disk on the server. If they are, any paying clinic owner can download every clinic's patients, finances and staff password hashes.

**Fix:** add `->middleware('tenant.backup-access')` to the download route. Add a regression test.

### 2. Patient documents open to every signed-in staff member (High)

`routes/web.php:167`, `PatientDocumentController::show`. The route is only behind `auth`. Tenant scoping stops other *clinics* (tested), but inside a clinic it does no role check. A cashier, an optical assistant, or an attendance-only user can step through `/patient-documents/1`, `/2`, … and download every scan, letter and report.

**Proof:** a Cashier downloaded a Doctor-uploaded scan by its ID → **HTTP 200**.

**Fix:** put the route under `access` and map `patient-documents.show` in `App\Support\Access\Screens` to the clinical permission that gives access to the patient file (the doctor and records roles).

### 3. Stored XSS in supplier name (High)

`resources/views/livewire/admin/purchase-order-component.blade.php:83`:

```blade
<td>{!! $po->supplier?->name ?? '<em class="text-slate-500">No supplier</em>' !!}</td>
```

Anyone who can add a supplier can set the name to `<img src=x onerror=…>`. The script then runs in the browser of the owner or manager who opens Purchase Orders, with their session. It can approve discounts, change roles or read data.

**Proof:** the payload came back unescaped in the page HTML.

**Fix:** `@if($po->supplier){{ $po->supplier->name }}@else<em …>No supplier</em>@endif`. I checked the other `{!! !!}` helpers (stock transfers, attendance flags): they escape with `e()`.

### 4. Vulnerable dependencies (High)

`composer audit` lists 46 advisories in `laravel/framework 13.23.0`, `symfony/*`, `league/commonmark` and `league/flysystem`. These matter for this app:

- **Temporary signed URL expiration bypass, including via numeric route parameters.** The scan-results share links (`/scan-results/{order}`, signed with an expiry) are exactly this case. An expired link could keep working.
- **Mass-assignment guard bypass via attribute-name normalisation.** 10 models use `$guarded = []`.
- **`in` / `exists` validation bypasses** and **numeric-exponent / JSON-body DoS** (high). Public endpoints such as booking and the ordering page take JSON input.
- **Symfony HTTP Foundation ReDoS via the `Cache-Control` header** (high). Unauthenticated.
- The critical *TokenGuard non-string credential* bypass needs the `token` guard. This app uses Sanctum and sessions, so its exposure is low, but the upgrade fixes it anyway.

**Fix:** `composer update laravel/framework "symfony/*" league/commonmark league/flysystem`, then run the suite again.

### 5. Production DB password in git history (High, known)

The old production DB password is still in `steps.html` history (one commit). Rotation was deferred earlier. Anyone with read access to the repository, or to any clone, has it. **Rotate it**, and if the repository is or becomes public, rewrite the history too.

### 6. CSV formula injection (Medium)

`Secretary/PatientsComponent` escapes values (`sanitizeCsvValue`). Most other exports pass names, notes and reasons to `fputcsv` raw: Doctor All Records, Appointments, Sales Records, Reports, Products, Refund logs, Optical. A patient name starting with `=`, `+`, `-` or `@` can arrive through the **public booking page**. It then runs as a formula when staff open the export in Excel.

**Fix:** one shared CSV writer that prefixes `'` to those characters, used by every export.

### 7. Headers and transport (Medium)

From `curl -I /login` locally:

- Present: `X-Frame-Options`, `nosniff`, `Referrer-Policy`, `Permissions-Policy`, session cookie `HttpOnly` + `SameSite=Strict` + encrypted sessions.
- Missing: **Content-Security-Policy** (would blunt XSS like #3) and **Strict-Transport-Security**.
- `X-Powered-By: PHP/8.3.36` reveals the exact version. Set `expose_php = Off`.
- Session cookie `Secure` depends on `SESSION_SECURE_COOKIE`. Make sure it is `true` on the hosted server, along with `APP_DEBUG=false`. Neither can be checked from here.

### 8. Minor observations

- `X-XSS-Protection: 1; mode=block` is obsolete. Drop it or set it to `0`.
- Attendance terminals authenticate with a 48-character token in the URL path. That is strong, but it ends up in web-server access logs. Keep those logs private.
- `PurchaseOrderComponent::render` search: `where(po_number) OR whereHas(supplier)` is not grouped. Filters combined with a search can match the wrong orders. This is a correctness issue, not a security one: clinic and branch scopes still apply.

## What held up well

- **Tenant isolation fails closed.** `BelongsToClinic` returns no rows when there is no clinic context and ignores a client-supplied `clinic_id`. 117 of 162 models are scoped. The unscoped rest are platform tables or are re-checked (`forSender` / `forOptical`). Cross-clinic URL guessing returned 404 in the existing tenancy tests.
- **Livewire actions re-check page access** (persistent `EnsureScreenAccess` / `EnsureOpticalAccess`). The optical link actions re-load requests through ownership-scoped queries, so changing a request ID in the browser does not work.
- **Login lockout works** (5 tries per login and IP: probe passed). Self-registration is off. Password reset gives the same answer whether or not the address has an account. Reset codes close after too many wrong tries.
- **Public endpoints:** the booking key and device token are 48 random characters, the ordering-page PIN locks per device and per page, the scan links are signed, and every public route is throttled.
- **Uploads** are checked against an extension and content allow-list. SVG logos are refused, and public file serving only allows `branding/` and `avatars/` names.
- **Raw SQL:** no user input reaches `DB::raw` or `*Raw` calls. The interpolated values are class constants.
- Sensitive files (`.env`, logs, `composer.json`, vendor) are not served. Telescope and Horizon are not exposed. `/pulse` and `/platform` redirect guests to login.

## Recommended order

1. Add `tenant.backup-access` to the backup download route, and deploy (#1).
2. Put patient documents behind a clinical permission (#2), and escape the supplier name (#3).
3. Upgrade Laravel / Symfony (#4). Rotate the DB password (#5).
4. Add the shared CSV escaper (#6). Add CSP and HSTS (#7).
5. Fix the two tests (#8 in the summary table).

The proof-of-concept tests for #1 to #3, plus login lockout, are in the session scratchpad (`PentestProbeTest.php`). Once fixed, they can be added to the suite as regression tests.

## Fixes applied (6 December 2026)

- **#1:** `admin.backup.download` now also has `tenant.backup-access`, so hosted clinics get 403 (`routes/web.php`).
- **#2:** `patient-documents.show` is behind `access` with `clinical.records` or `scans.desk` (`Screens::MAP`). In `PatientDocumentController`, staff without `clinical.records` can only open documents attached to a scan order. The Scan Desk can therefore still open scan results, but not the rest of the patient file.
- **#3:** the supplier name is escaped on the Purchase Orders page.
- `tests/Feature/SecurityReviewTest.php` (6 tests) keeps these closed, along with login lockout.

## Second round (6 December 2026)

### #6: CSV exports: fixed

`App\Support\Csv::put()` now writes every CSV row in the app: 100 calls in 26 files, replacing `fputcsv`. Text starting with `=`, `+`, `-`, `@`, a tab or a return gets a leading `'`, so Excel or Sheets shows it as text and never runs it. Plain numbers and phone numbers (`-50`, `+233 24 000 0000`) are left unchanged. Tested in `tests/Unit/CsvSafetyTest.php`.

### #7: Browser security headers: fixed

`App\Http\Middleware\SecurityHeaders` now runs on **every** response (it moved to the global middleware), including redirects, error pages and files. Before, it was last in the web group and skipped those.

- **Content-Security-Policy:** scripts, styles and fonts load only from this app (plus Google Fonts and the mixkit alert sound). Data can only be sent back to this app (`connect-src`, `form-action`). Plugins and `<base>` hijacking are blocked, and only this app can frame its pages. Inline scripts are still allowed, because the pages, Livewire and Alpine need them; removing that would be a large refactor.
- **Strict-Transport-Security** (1 year) on HTTPS in production. It does not include subdomains, because clinics' own booking domains may have subdomains that we don't run.
- `X-Powered-By` removed. `X-XSS-Protection` set to `0`, the current advice.
- Checks: `tests/Feature/SecurityHeadersTest.php`. A throwaway test opened all 113 pages as five roles and found no outside source except the two allowed. In a real browser, on a local copy of the live data, the dashboard, patients, POS, doctor, reports and settings pages showed no policy violations, and Livewire search and the guided tour worked.

### #9: moment: fixed

Upgraded to 2.31.0. The app doesn't use it, but it is in `package.json`.

### #4: Laravel / Symfony upgrade: blocked, ready to retry

The upgrade was resolved and locked (Laravel 13.23.0 → 13.45.0, Symfony 7.4.15 → 7.4.25, CommonMark 2.10.11, Flysystem 3.36), but the packages could not be installed. `api.github.com` and `codeload.github.com` time out from this machine (Packagist answers), and Composer reports that as "Permission denied". The project files were put back to the working versions. The new `composer.json` and lock are saved in the session scratchpad. When GitHub can be reached, run:

```
composer update laravel/framework "symfony/*" league/commonmark league/flysystem league/flysystem-local --with-dependencies
```

with `laravel/framework` pinned to `13.45.0`, then the full test suite. Watch `brick/math` 0.18 → 1.0 (a major version, pulled in by ramsey/uuid; the app doesn't use it directly).

### #5: Database password: owner action needed (now Critical)

The dump of 4 December shows the live database on a **public** Laravel Cloud host (`…eu-west-2.public.db.laravel.cloud`). The old password is in commit `43654d1` (`steps.html`, 1 October). Anyone who has the repository can try to connect from the internet. This can't be done from code. In order:

1. **Laravel Cloud → your environment → Database → reset / rotate the password** (or create a new database user and delete the old one). Cloud updates the environment's `DB_PASSWORD` itself when the database is attached. If you set it by hand, update it under **Environment variables**, then **redeploy**.
2. In the same Database settings, **turn off public access** if the plan allows. If you need it for phpMyAdmin or backups, restrict it to your own IP.
3. Check the app still loads and the scheduler/worker is running after the redeploy.
4. Old copies: phpMyAdmin dumps such as `Downloads\saas (10).sql` contain every patient, password hashes and the clinics' SMS/WhatsApp/SMTP keys. Keep them encrypted, or delete them once they're not needed.
5. If the GitHub repository is public, or will be shared, rewrite history to remove `steps.html` (`git filter-repo --path steps.html --invert-paths`). Rotating the password is the real fix; the rewrite only tidies up.

### #4: Laravel / Symfony upgrade: done (7 December 2026)

Installed once GitHub could be reached: Laravel 13.23.0 → 13.45.0, Symfony 7.4.15 → 7.4.25, CommonMark 2.10.11, Flysystem 3.36, plus their dependencies (including brick/math 1.0). `composer audit` now reports **no advisories**.

The upgrade exposed a clash with the desktop package: NativePHP 2.2.1's `native:db:wipe` inherited Laravel's `db:wipe` name. Under Laravel 13.45 it then *replaced* `db:wipe`, so `migrate:fresh` emptied the desktop SQLite file instead of the test database, and 16 tests failed on leftover rows. NativePHP 2.3.1 declares its own name, which fixes it. `migrate` itself was never affected, so deploys were safe. NativePHP was updated with `--no-scripts`, so the committed desktop files in `nativephp/electron/` stay as they are.

Full suite on the final packages: 1,545 tests, only the two failures that were already there before (night schedule, before-noon reminder test).
