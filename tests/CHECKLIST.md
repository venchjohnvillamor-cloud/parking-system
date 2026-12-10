# PARKWISE Step 11 Security and Functional Checklist

Run destructive or concurrent scenarios only against a disposable local
database. Back it up first. Do not use production customer or payment data.

## Automated and source review

- [x] Run PHP syntax checks on changed application files.
- [x] Run `php tests/run.php` (the local validation used `php -d extension=gd tests/run.php` because GD is disabled in the current CLI configuration).
- [x] Run `composer audit`.
- [x] Run `git diff --check`.
- [x] Source-only security review of role gates, CSRF, prepared queries, output
  encoding, customer ownership checks, uploads, QR flows, and requested
  parking cases: no confirmed vulnerabilities reported. The abuse cases were
  assessed statically, not exercised against a running database.
- [ ] Run these checks against the installed Step 10 schema and authenticated
  admin, attendant, and customer accounts. Record environment and result below.

## Role access and customer-data isolation

- [ ] While signed out, open admin and attendant pages directly; expect login
  or an authorization response, never protected content.
- [ ] While signed in as a customer, open every admin and attendant URL
  directly, including dashboards, locations, slots, rates, settings, staff,
  reports/exports, sessions, payments, reservations, and the QR scanner.
  Expect HTTP 403 or the application's documented role-denial behavior.
- [ ] Check the admin route set: `admin.php`, `admin_locations.php`,
  `admin_slots.php`, `admin_rates.php`, `admin_settings.php`,
  `admin_staff.php`, `admin_vehicles.php`, `admin_reservations.php`,
  `analytics.php`, and `analytics_export.php`.
- [ ] Check the attendant route set: `attendant.php`, `qr_scanner.php`,
  `parking_sessions.php`, `payments.php`, and `admin_reservations.php`.
- [ ] Check customer routes and endpoints: `customer.php`,
  `customer_availability.php`, `vehicles.php`, `vehicle_qr.php`,
  `reservations.php`, `payments.php`, `payment_receipt.php`, and `profile.php`.
- [ ] Check shared authentication routes: `login.php`, `register.php`, and
  `logout.php`; public registration must create only customer accounts.
- [ ] Confirm an attendant cannot open admin-only management, settings,
  staff, or analytics/export pages.
- [ ] As Customer A, change IDs in vehicle, reservation, payment/receipt, and
  session URLs/forms to records belonging to Customer B. Expect denial or a
  not-found response and no data or state change.
- [ ] Verify list, detail, receipt, JSON, and download endpoints enforce the
  same ownership checks as their parent pages.
- [ ] Verify every state-changing form rejects a missing, invalid, or stale
  CSRF token and accepts a valid token.

## Input, SQL, and output handling

- [ ] Submit malformed IDs, out-of-range numbers, unexpected enum values,
  overlong strings, and SQL-like input in forms and filters. Expect
  validation/denial without SQL errors or data disclosure.
- [ ] Verify database reads and writes use prepared statements, including
  customer-scoped record lookups.
- [ ] Use markup/script-like text in editable names, addresses, vehicle
  details, and search inputs. Confirm it is rendered as text in HTML,
  receipts, and exports.
- [ ] Confirm report exports treat user/database text as strings, not
  spreadsheet formulas.

## Upload validation

- [ ] Upload a valid JPEG and PNG below the 5 MB limit; confirm the server
  renames each file and displays it correctly.
- [ ] Reject files larger than 5 MB, PHP/HTML/SVG files, and renamed executable
  files whose actual MIME type is not an allowed image.
- [ ] Submit a missing upload, upload error, and invalid location ID. Confirm
  a clear error and no invalid database path is saved.
- [ ] Confirm uploaded files cannot execute as PHP and stored filenames do
  not preserve attacker-controlled paths or names.

## QR and parking-flow abuse cases

- [ ] Confirm the database stores only QR token hashes. Scan a valid token once
  and verify a single-use token cannot be reused.
- [ ] Reject unknown, malformed, expired, revoked, already-used, or wrong-type
  QR tokens without creating a session or changing a slot.
- [ ] Create two overlapping reservations for the same slot concurrently
  from separate customer sessions. At most one may succeed; confirm the
  overlap check runs while the slot is locked in the transaction.
- [ ] Move a reservation past its configured grace period. Confirm page-load
  expiry and the CLI expiry job mark it Expired and release availability.
- [ ] Attempt entry with an expired reservation QR and a QR for another
  customer's reservation. Confirm both are rejected.
- [ ] Attempt checkout without recording a Paid payment. Confirm the session
  stays Active and the slot stays Occupied.
- [ ] Re-submit a used session QR after successful checkout. Confirm no second
  payment or checkout occurs.
- [ ] Set a disposable slot to Maintenance. Confirm customers cannot reserve
  it, attendants cannot assign it for entry, and analytics excludes it from
  the usable-slot occupancy denominator.
- [ ] Confirm rejected and successful QR scans, payment actions, and relevant
  account changes appear in `activity_logs`.

## Result record

| Date / environment | Check | Result / evidence |
|---|---|---|
| 2026-12-10, local workspace | Static security review | No confirmed vulnerabilities reported |
| 2026-12-10, local PHP CLI | Helper tests, PHP lint, Composer audit, diff check | Passed |
| 2026-12-10, localhost browser | Signed-out admin URL | Redirected to login |
| Pending | Authenticated role/IDOR and parking-flow cases | Requires migrated test database and test accounts |

