# ParkEase Step 13 Security and Functional Checklist

Run destructive or concurrent scenarios only against a disposable local
database. Back it up first. Do not use production customer or payment data.

## Automated and source review

- [x] Run PHP syntax checks on changed application files.
- [x] Run `php tests/run.php` (the local validation used `php -d extension=gd tests/run.php` because GD is disabled in the current CLI configuration).
- [x] Run `composer audit`.
- [x] Run `git diff --check`.
- [x] Source-only security review of role gates, CSRF, prepared queries, output
  encoding, customer ownership checks, QR flows, and requested
  parking cases: no confirmed vulnerabilities reported. The abuse cases were
  assessed statically, not exercised against a running database.
- [ ] Run these checks against the installed Step 13 schema and authenticated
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

## Location capacity and slot grid

- [ ] Apply `parkwise_step13_remove_lot_maps_and_limit_slots.sql` to a
  disposable Step 12 database after making a backup. Confirm coordinate,
  image-path, and slot-position columns are removed and the default
  `max_slots_per_location` setting is 20.
- [ ] Confirm no role/page loads Leaflet or shows a map, directions link, lot
  picture, upload form, or slot-position editor.
- [ ] As a customer, check the text-only location cards and slot grid at
  360px, 768px, and 1280px. Confirm floors group slots when present, statuses
  have text labels, only Available slots have a Select link, and the grid uses
  two, four, and five columns respectively.
- [ ] As an admin, check location capacity on the location list, location
  details, and slot-management page. Confirm Maintenance slots count toward
  the configured limit.
- [ ] With a 20-slot limit, add one slot when 19 exist, then confirm Add slot
  and Bulk add are disabled at 20. Submit a crafted POST while full and
  confirm the server rejects it.
- [ ] Try a bulk request containing existing numbers and new numbers. Confirm
  existing numbers are counted as skipped, and reject the entire request if
  the number of new slots exceeds remaining capacity.
- [ ] Try a bulk range over 200 numbers and confirm it is rejected. Test the
  setting boundaries: 1 and 500 save; 0, 501, fractions, and non-numeric
  input are rejected.
- [ ] On a disposable database, run
  `php app/cli/trim_slots_to_limit.php --dry-run` and verify it lists the
  deletion plan without writes. Check it retains every slot with session or
  reservation history and every Occupied or Reserved slot, and keeps the
  lowest natural slot numbers for remaining capacity.
- [ ] Test a location with more protected slots than the limit. Confirm the
  tool reports it and makes no changes. Then run `--apply` on a separate
  disposable fixture and confirm each deletion is logged in `activity_logs`
  and no protected slot is removed.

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

