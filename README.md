# ParkEase

ParkEase is a PHP/MySQL parking-management system. It includes customer,
attendant, and admin roles; parking locations, slots, rates, vehicle QR codes,
reservations, parking sessions, payments, and admin reporting.

## Project structure

  admin_locations.php  Responsive admin location table and status actions
  admin_location_form.php  Add/edit location details
  admin_slots.php      Admin slot management with filters and pagination
  assets/
    css/app.css        Responsive ParkEase styling
    js/                QR, availability, and scanner scripts
  ...                  Authentication, profile, and role dashboard pages
```text
app/
  database.php          Shared PDO connection
  bootstrap.php         Request/session bootstrap
  auth.php              Authentication and role helpers
  fees.php              Hourly parking fee calculation
  qr_tokens.php         Hashed permanent and temporary QR token helpers
  system_settings.php   Reservation and capacity setting defaults and validation
  includes/
    header.php          Shared page header
    footer.php          Shared page footer
    helpers.php         Escaping, form, and CSRF helpers
  views/                Compatibility wrappers for existing page includes
  cli/create_admin.php  One-time local first-admin setup
  cli/seed_default_users.php  Local-only admin/attendant seed
  cli/expire_reservations.php  CLI reservation-expiry job
  cli/trim_slots_to_limit.php  Safe location-capacity trim utility
database/
  schema.sql            ParkEase's 11-table schema and sample records
  migrations/
    parkwise_archive_legacy.sql
    parkwise_step4_rates_settings.sql
    parkwise_step5_vehicles_qr.sql
    parkwise_step6_reservations.sql
    parkwise_step10_analytics.sql
    parkwise_step11_multilocation.sql
    parkwise_step12_reservation_lifecycle.sql
    parkwise_step13_remove_lot_maps_and_limit_slots.sql
    parkwise_default_test_accounts.sql
app/
  analytics.php          Filtered analytics queries and date-range helpers
  cli/seed_analytics_demo.php  Local 30-day analytics test-data seeder
config.example.php      Local database configuration template
config.local.php        Local credentials; git-ignored
public/                 Customer vehicles/QR, admin, profile, and dashboards
```

## Database setup

Start Apache and MySQL in XAMPP. In phpMyAdmin, select `parking_system` and
import `database/schema.sql`. It creates these tables:

`users`, `vehicles`, `parking_locations`, `parking_slots`, `parking_rates`,
`reservations`, `parking_sessions`, `qr_codes`, `payments`, `activity_logs`,
and `system_settings`.

The script seeds three hourly rates (Motorcycle PHP 20, Car PHP 40, SUV/Van
PHP 50) with `is_sample = 1`, three Davao sample locations with 20 slots each,
and reservation settings including a 20-slot-per-location default. The sample
locations include Open Lot, Shopping Center, and Multi-Level Building types;
the building's slots are split across three floors. Replace sample details and
rates before using the system.

### Fresh XAMPP setup

1. Install XAMPP with PHP 8.2 or newer and start **Apache** and **MySQL** from
   the XAMPP Control Panel. Keep the project under `C:\xampp\htdocs\parking-system`.
2. In `C:\xampp\php\php.ini`, enable the `gd` extension by removing the
   leading semicolon from `;extension=gd`, then restart Apache. This is
   required by PhpSpreadsheet for Excel reports.
3. Copy `config.example.php` to `config.local.php`. Set the local MySQL host,
   database name (`parking_system`), username, and password. Do not commit or
   share `config.local.php`.
4. Open `http://localhost/phpmyadmin/`, choose **Import**, and import
   `database/schema.sql`. For an existing earlier-project database, follow the
   archive/import procedure below instead.
5. From PowerShell in the project folder, install PHP dependencies:

   ```powershell
   composer install
   ```

   Composer requires PHP extensions declared by the packages, including
   `pdo_mysql`, `gd`, `zip`, `mbstring`, and XML support. Resolve any
   Composer platform error by enabling the named XAMPP extension in
   `php.ini` and restarting Apache.
6. Create the first admin from XAMPP Shell or PowerShell:

   ```powershell
   & 'C:\xampp\php\php.exe' app\cli\create_admin.php
   ```

   The command suggests `admin@gmail.com` as the email if you leave that
   prompt blank, and prompts for the password privately. Register customers
   at `http://localhost/parking-system/public/register.php`, then open
   `http://localhost/parking-system/public/`.
7. For local-only default admin and attendant accounts, follow
   **Default test accounts** below. Do not use the test credentials outside
   local development.
8. For existing ParkEase databases, back up first and apply each applicable
   migration once, in order (Steps 4, 5, 6, 8, 10, 11, 12, 13, then the
   `parkwise_default_test_accounts.sql` migration). Do not apply a migration
   to a database that has not yet been converted from the earlier schema.
9. Run the local test suite from the project root:

   ```powershell
   & 'C:\xampp\php\php.exe' tests\run.php
   ```

   See [tests/CHECKLIST.md](tests/CHECKLIST.md) for role, authorization,
   token, slot-capacity, and parking-flow checks.

### Existing database created from the earlier project

Back up the database first. The archive migration preserves the previous
`users`, `parking_slots`, `parking_rates`, and `bookings` tables by renaming
them with a `legacy_` prefix. It does not merge old records into the new
ParkEase model.

1. In phpMyAdmin, select `parking_system` and run
   `database/migrations/parkwise_archive_legacy.sql` once.
2. Import `database/schema.sql` into the same database.
3. Do not run `001_operations_fields.sql`; that is an old-project migration.

Old parking-operation URLs are kept behind role checks and redirect to the
appropriate placeholder dashboard; their legacy SQL workflows are not active
against the new schema.

The schema indexes reservation intervals and rejects invalid time ranges.
The later reservation workflow must serialize writes by locking the selected
slot row, then check for overlapping Pending, Confirmed, and Checked-in
reservations in the same transaction. Active parking sessions are protected
against duplicate slot occupancy by a unique generated-column index.

## Local configuration and connection

If needed, copy `config.example.php` to `config.local.php`, then set the
database credentials locally. Keep `config.local.php` private; it is
git-ignored. The shared connection is exposed as `$pdo` by
`app/bootstrap.php`; the connection uses PDO exceptions, associative fetches,
and native prepared statements.

## Step 2: Authentication and roles

1. Make sure the new schema is installed and `config.local.php` connects to
   `parking_system`.
2. Register at `http://localhost/parking-system/public/register.php`. Public
   registration always creates a `customer`; it does not accept a role field.
3. Log out and sign back in. Confirm the customer dashboard opens and the
   account can update its name/email and change its password from **Profile**.
4. As a customer, open `admin.php` and `attendant.php` directly; both should
   return HTTP 403. The admin and attendant dashboards likewise reject other
   roles.
5. Create the first admin from PowerShell or XAMPP Shell in the project root:

   ```powershell
   & 'C:\xampp\php\php.exe' app\cli\create_admin.php
   ```

   The command is CLI-only, allows setup only while no admin exists, and
   suggests `admin@gmail.com` if the email prompt is left blank and prompts
   for the password without echoing it. Sign in as that admin and use
   **Attendants** to create attendant accounts. No public form can create an
   admin or attendant.
6. After registering, logging in (including a failed attempt), logging out,
   changing a profile/password, and creating an attendant, verify the audit
   records:

   ```sql
   SELECT u.email, a.action, a.created_at
   FROM activity_logs AS a
   LEFT JOIN users AS u ON u.user_id = a.user_id
   ORDER BY a.log_id DESC
   LIMIT 20;
   ```

Sessions regenerate their ID after login and registration. Authentication,
profile changes, and attendant creation use prepared statements and CSRF
tokens; stored passwords use `password_hash()` and are checked with
`password_verify()`. Passwords must be at least 7 characters and no more than
72 bytes so `PASSWORD_DEFAULT` bcrypt cannot silently ignore trailing input.
Seven-character passwords are less resistant to guessing; use a longer,
unique password for admin and attendant accounts.

## Default test accounts

These accounts are only for a local development database. The seed script
stores `password_hash()` results, never plaintext passwords. It skips an email
that already exists and does not replace that account's password or role.
Change both passwords before using the system anywhere else.

- **Admin** — email: `admin@gmail.com`; password: `admin123`
- **Attendant** — email: `attendant@gmail.com`; password: `attendant123`

Run the seeder from the project root:

```powershell
& 'C:\xampp\php\php.exe' app\cli\seed_default_users.php
```

New databases include `users.must_change_password` in `database/schema.sql`.
For an existing ParkEase database, back it up and apply
`database/migrations/parkwise_default_test_accounts.sql` once before running
the seeder. The column defaults to `0`, so accounts created through normal
registration, first-admin setup, or attendant management are not forced to
change their password.

To require the seeded accounts to change their passwords after logging in,
add this entry to the existing `security` array in `config.local.php`:

```php
'force_password_change' => true,
```

The setting is `false` in `config.example.php` so local testing can use the
default credentials. With enforcement enabled, flagged accounts are redirected
to `public/change_password.php` and cannot open other authenticated pages
until they save a new password. The flag is then cleared.

## Step 3: Admin locations and slots

The admin dashboard reads slot counts and sums only `Paid` payments created
today. The sidebar links to the dashboard, parking locations, parking slots,
parking rates, user management, settings, and (after Step 10) Reports and
Analytics.

1. Sign in as an admin. **Parking Locations** shows a compact table with each
   location's status, capacity, and occupancy excluding Maintenance slots.
   The table becomes stacked rows on phones.
2. Use **Add location** or **Edit** to set the name, code, address, parking
   type, operating hours, and status. Location pages are text-only; maps,
   coordinates, pictures, uploads, and slot-position editing are not used.
3. Open **View slots**, select a location, and add or edit slots. Slot numbers
   are unique within a location; floor labels are optional. The page shows
   total capacity, filters on the server, and paginates at 20 rows. Slots
   referenced by reservations or parking sessions cannot be deleted.
4. The default maximum is 20 slots per location, including Maintenance slots.
   Change **Maximum slots per location** in **Settings** to a whole number
   from 1 to 500. Add and bulk-add actions lock the location row and reject
   requests that exceed the remaining capacity without partially inserting.
   Bulk add skips existing slot numbers and is limited to 200 generated
   numbers per submission.

To safely reduce existing over-limit locations, first run a dry run and review
each listed deletion or protected-location warning:

```powershell
& 'C:\xampp\php\php.exe' app\cli\trim_slots_to_limit.php --dry-run
```

The tool keeps slots with session or reservation history and slots marked
Occupied or Reserved, then fills remaining capacity with the lowest natural
slot numbers. If protected slots alone exceed the configured limit, the tool
does not change that location. After reviewing the output, apply the plan:

```powershell
& 'C:\xampp\php\php.exe' app\cli\trim_slots_to_limit.php --apply
```

Each deletion is transactional per location and adds an `activity_logs` row.

The location manager shows total and usable slot counts, occupancy excluding
Maintenance slots, and revenue from paid payments attached to completed
sessions. Inactive locations remain visible to admins and attendants, but are
hidden from customers and cannot receive new reservations or walk-in entries.
Reservations are checked against the selected location's opening and closing
times on the server.

For an existing ParkEase database, back it up and apply
`database/migrations/parkwise_step11_multilocation.sql` once after the earlier
ParkEase migrations. It preserves current locations, assigns them unique
codes, adds location metadata and nullable slot floors, and inserts the three
sample locations and their 20-slot sets.

To add the Davao City starter locations to your configured local database, run
this from the project root:

```powershell
C:\xampp\php\php.exe app\cli\seed_davao_locations.php
```

Run it after the multi-location and capacity migrations. It skips location
names that already exist and fills each seeded location to 20 slots, subject
to the configured maximum. Verify parking access, capacity, and operating
hours with each site before accepting bookings.

For an existing database already through Step 12, back it up and apply
`database/migrations/parkwise_step13_remove_lot_maps_and_limit_slots.sql`.
This drops obsolete location-coordinate/image and slot-position columns and
inserts the 20-slot default. New databases already use the updated
`database/schema.sql`.

## Step 4: Parking rates and reservation settings

The admin sidebar links to **Parking Rates** and **Settings**. Hourly rates
can be added for a supported vehicle type, edited, activated, or deactivated.
Adding a rate activates it and retains the previous rate as inactive. Fee
calculation rounds parking time up to whole hours; zero minutes costs zero,
and the calculator returns integer cents.

The settings page stores these editable values in `system_settings`:

- `reservation_grace_minutes` (default 30): minutes after reservation start
  before an unclaimed reservation expires.
- `reservation_window_days` (default 7): maximum advance booking period; 0
  means no limit.
- `cancellation_cutoff_minutes` (default 60): customers must cancel at least
  this many minutes before start; 0 permits cancellation any time before
  start, and -1 disallows customer cancellation after confirmation.
- `max_slots_per_location` (default 20): whole-number cap from 1 to 500,
  counting all statuses including Maintenance.

The reservation rules are enforced by the reservation workflow in Step 6.

For an existing ParkEase database created before Step 4, back it up and run
`database/migrations/parkwise_step4_rates_settings.sql` once. It adds the
active-rate tracking, retains older rates as inactive, and inserts any
missing defaults without replacing settings already saved. New databases get
these changes from `database/schema.sql`.

To test the Step 4 pages:

1. Sign in as an admin and open **Parking Rates**. Add a new rate for a
   vehicle type that already has a seeded rate; confirm the previous rate is
   retained as inactive. Edit, deactivate, and reactivate rates, then confirm
   the statuses and amounts persist after refresh.
2. Open **Settings**. Change each value and save. Try `1.5`, a negative
   grace/window value, `-2` for the cancellation cutoff, and 0 or 501 for the
   slot cap; each must be rejected with a field-specific whole-number message.
   Confirm `0` and cancellation cutoff `-1` save successfully.
3. In phpMyAdmin, verify the saved values and audit entries:

   ```sql
   SELECT setting_name, setting_value
   FROM system_settings
   WHERE setting_name IN (
       'reservation_grace_minutes',
       'reservation_window_days',
       'cancellation_cutoff_minutes',
       'max_slots_per_location'
   )
   ORDER BY setting_name;

   SELECT vehicle_type, hourly_rate, is_active, is_sample
   FROM parking_rates
   ORDER BY vehicle_type;

   SELECT user_id, action, created_at
   FROM activity_logs
   WHERE action LIKE 'parking_rate_%' OR action = 'system_settings_updated'
   ORDER BY log_id DESC
   LIMIT 20;
   ```

## Step 5: Customer vehicles and QR codes

Customers can add, edit, and delete vehicles from **My vehicles**. Plate
numbers are uppercased and globally unique. A vehicle with reservation or
parking-session history cannot be deleted. Admins can view all vehicles and
their owners from **Vehicle Management**.

Each vehicle receives a stable permanent QR token. The QR image is rendered
on demand for viewing or printing; only a SHA-256 hash of the token is stored
in `qr_codes`. The stable token is derived using HMAC, so the signing secret
must remain private and unchanged to keep previously printed codes valid.

Generate a unique 32-byte secret locally:

```powershell
& 'C:\xampp\php\php.exe' -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
```

Add the generated 64-character hexadecimal value under
`security.vehicle_qr_secret` in `config.local.php`. Do not use the example
placeholder as a live secret or share the value. The reusable
`create_temporary_qr_token()` helper in `app/qr_tokens.php` creates a hashed,
expiring reservation or session token and accepts a single-use flag; it is
provided for later workflow steps.

For an existing ParkEase database, back it up and run
`database/migrations/parkwise_step5_vehicles_qr.sql` once, after any earlier
ParkEase migrations. New databases already include these fields and
constraints in `database/schema.sql`.

To test Step 5:

1. Sign in as a customer and open **My vehicles**. Add a vehicle and confirm
   the plate is normalized and the QR code can be viewed and printed. Refresh
   the QR page and confirm the same code remains valid.
2. Try registering the same plate under another customer; the duplicate must
   be rejected. Edit a vehicle, then delete one without parking history.
   Attempt to delete a vehicle with reservation/session history and confirm
   the page explains why it is protected.
3. Sign in as an admin and open **Vehicle Management**. Confirm the vehicle,
   owner name, and owner email appear. Check `qr_codes` to confirm only hashes
   are stored:

   ```sql
   SELECT token_type, vehicle_id, token_hash, expires_at,
          is_single_use, is_used, status
   FROM qr_codes
   ORDER BY qr_id DESC;
   ```

## Step 6: Reservations

Customers reserve from **Reservations**. A responsive, floor-grouped slot grid
shows every slot with a text status; only available slots can be selected.
Availability is calculated for the chosen arrival time.
The grace period defines the reservation interval; the selected slot is
locked inside a transaction before overlapping reservations are checked and
the confirmed reservation QR token is generated. Only its hash is stored.
Customers can view or refresh the QR while the arrival window is open and
cancel only when the configured cutoff permits it.

Admins and attendants can filter and review all reservations at
`admin_reservations.php`. Reservation expiry runs whenever customer or staff
reservation pages load, so it works without a scheduler in XAMPP. It can also
be run manually or scheduled with Windows Task Scheduler:

```powershell
& 'C:\xampp\php\php.exe' app\cli\expire_reservations.php
```

For an existing database already on the Step 5 ParkEase schema, back it up and
run `database/migrations/parkwise_step6_reservations.sql` once. It replaces
the interval lookup index with one optimized for slot/status overlap checks.
New databases already have that index in `database/schema.sql`. If you still
have the earlier project database, follow the archive/import sequence above
before applying Step 4, Step 5, and Step 6 migrations in order.

To test Step 6:

1. Sign in as a customer with at least one registered vehicle. Open
   **Reservations**, select an arrival time, and check the floor-grouped slot
   grid. At desktop/tablet/phone widths it uses five/four/two columns. Select
   an available slot and registered vehicle, then confirm. The reservation
   should appear as Confirmed and show a QR code.
2. Try to reserve the same slot for the same arrival window in a second
   customer account; it must be rejected. Try a different non-overlapping
   arrival window; it should be allowed. Refresh the reservation page, use
   **Show / refresh QR**, and confirm the new code is displayed.
3. Cancel before the configured cutoff and confirm the status changes to
   Cancelled. Try cancelling after the cutoff (and with cutoff `-1`) and
   confirm the request is rejected. A reservation within the grace window
   should not be cancellable after its start time.
4. Sign in as an admin and an attendant separately. Open
   `admin_reservations.php` and confirm both can review reservations; a
   customer opening that URL must receive HTTP 403.
5. To test expiry without waiting for a real arrival window, use a test
   reservation and adjust its times in phpMyAdmin so its grace period is past.
   For a 30-minute grace period, for example:

   ```sql
   UPDATE reservations
   SET start_time = DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 32 MINUTE),
       end_time = DATE_SUB(CURRENT_TIMESTAMP, INTERVAL 2 MINUTE)
   WHERE reservation_id = 1 AND status = 'Confirmed';
   ```

   Replace `1` with the test reservation ID. Load either reservation list or
   run the CLI command above. Verify the reservation changes to Expired and
   its active reservation QR is expired. Do this only to a test record.

Review current reservation statuses and QR hashes with:

```sql
SELECT r.reservation_id, r.status, r.start_time, r.end_time,
       s.slot_number, v.plate_number, u.email
FROM reservations AS r
JOIN parking_slots AS s ON s.slot_id = r.slot_id
JOIN vehicles AS v ON v.vehicle_id = r.vehicle_id
JOIN users AS u ON u.user_id = r.user_id
ORDER BY r.reservation_id DESC;

SELECT token_type, reservation_id, token_hash, expires_at, is_single_use, status
FROM qr_codes
WHERE token_type = 'Reservation'
ORDER BY qr_id DESC;
```

## Step 7: Vehicle entry and exit

Attendants and admins can open **QR Scanner**. Camera scanning uses the local
`html5-qrcode` bundle and requires HTTPS or `localhost`; the page explains
when the origin is not secure and always provides a manual 64-character token
entry fallback. A permanent vehicle QR opens slot assignment unless the
vehicle has a current confirmed reservation, in which case it is checked in
to its reserved slot. A reservation QR checks in only during its arrival
window. Entry locks the slot, creates an active parking session, marks a
reservation Checked-in when applicable, and creates a hashed, expiring
session QR.

Scanning a session QR calculates the current fee using the active hourly rate
and opens the attendant payment form. Payment and exit are completed together
in Step 8. Session QR codes expire after one year.

Admins and attendants can filter **Parking Sessions** by status, entry date,
plate, slot, location, or customer. Every submitted QR scan and result is
written to `activity_logs`.

No schema migration is required for Step 7; the existing `parking_sessions`,
`payments`, and `qr_codes` tables already support these operations. The
scanner bundle is vendored at `public/assets/js/vendor/html5-qrcode.min.js`,
with its Apache-2.0 license alongside it. `package.json` and
`package-lock.json` declare the matching npm dependency.

To test Step 7:

1. Sign in as an attendant and open **QR Scanner**. On `localhost`, allow
   camera access and scan a customer's vehicle QR. Alternatively, copy the
   manual token from the customer's QR page and paste it into the fallback.
   Assign an available slot and record entry. Verify the slot becomes
   Occupied and the page displays the session QR.
2. Scan a confirmed reservation QR during its arrival window. Verify it is
   checked in and assigned to its reserved slot. Try an expired, revoked, or
   already-used reservation/session QR and confirm the page reports why it
   was rejected. A vehicle already in an active session must also be rejected.
3. Scan the session QR and confirm the current fee appears. The attendant
   payment and checkout form is described below in Step 8.
4. Open **Parking Sessions** as admin and attendant. Filter by status/date
   and search by plate or slot. Check scan outcomes in `activity_logs`:

   ```sql
   SELECT user_id, action, created_at
   FROM activity_logs
   WHERE action LIKE 'qr_scan_%'
      OR action LIKE '%entry%'
      OR action LIKE '%exit%'
   ORDER BY log_id DESC
   LIMIT 40;
   ```

5. To verify the camera restriction, open the scanner over plain HTTP using
   the machine's LAN IP. It should show the HTTPS/localhost explanation and
   leave manual token entry available.

## Step 8: Payments and receipts

At exit, an attendant scans the session QR, selects Cash, GCash (manually
verified), Card (manually verified), or Other, and enters the amount received.
There is no online payment gateway. Cash overpayment is recorded separately
from the amount due and the page displays the change; non-cash methods require
the exact fee. The attendant's payment record, session completion, exit time,
slot release, and QR revocation are committed in one database transaction.

The receipt is generated on demand with TCPDF and includes a stable receipt
number, lot/location, plate, entry and exit times, duration and billable hours,
the hourly-rate snapshot, total, amount received, change, method, and attendant.
Customers can view only their own payment history and receipts; attendants and
admins can review all payment records. The Payments page includes Paid and
Unpaid filters.

After updating `composer.json`/`composer.lock`, install PHP dependencies from
the project folder:

```powershell
composer install
```

For an existing ParkEase database, back it up and apply
`database/migrations/parkwise_step8_payments.sql` once. The migration backfills
`amount_received` for prior payment rows and adds rate and attendant snapshots.
New databases get these columns from `database/schema.sql`. No real payment
gateway is used.

If you inserted a disposable Paid test row during Step 7 for a session that is
still Active, remove only that known test row from a local test database before
testing the new atomic checkout. Do not delete real payment records.

To test Step 8:

1. Sign in as an attendant, open **QR Scanner**, and scan an active session QR.
   Confirm the amount due and hourly rate are shown.
2. Try submitting less than the fee; checkout should be rejected and the slot
   should remain Occupied. For Cash, submit more than the fee and verify that
   the extra amount is saved as received and change is shown. For GCash, Card,
   or Other, verify only the exact amount is accepted.
3. Confirm a successful payment creates one Paid payment row, completes the
   session with its exit time and total fee, frees the slot, and consumes the
   session QR. Use the **Download PDF receipt** link and verify its details.
4. Open **Payments** as an admin or attendant and filter Paid/Unpaid. Sign in
   as a customer and confirm only that customer's payment history and receipts
   are visible.
5. To confirm the transaction is atomic, retry a session after successful
   checkout or submit a stale QR. It should be rejected without a duplicate
   payment or additional slot change.

## Step 9: Customer portal

The customer dashboard summarizes live slot availability by location,
registered vehicles and their permanent QR pages, active reservations, the
current parking session with a one-second duration timer and hourly fee
estimate, recent completed parking history, and recent payments with receipt
links. Availability is refreshed in the background every 30 seconds; session
timers continue locally without reloading the page. Customers can review
their full payment history from **Payments**.

The JSON availability endpoint requires a customer session and sends private,
non-cacheable responses. It returns slot labels and text statuses as well as
counts, so status is not communicated by color alone. No database changes are
required for Step 9; the current ParkEase schema through Step 8 is required.

To check the customer-facing pages on a 360 px viewport, sign in as a customer
and inspect the dashboard, My Vehicles, each vehicle QR page, Reservations,
Payments, Profile, and any payment receipt. Confirm page content fits the
viewport (wide data tables may scroll inside their own container), availability
updates without a page reload, and the active-session duration and estimated
fee update while the page remains open.

## Step 10: Analytics and reports

The admin-only **Reports and Analytics** page has Today, Last 7 days, Last 30
days, and Custom date filters. It reports daily and monthly paid revenue,
occupancy rate, peak entry hours, vehicle type counts, and slot utilization.
Revenue includes only Paid payments attached to Completed sessions. Occupancy
is occupied slots divided by usable slots; Maintenance slots are excluded.
Daily occupancy uses an end-of-day snapshot, except today uses the current
time. Slot utilization is occupied session time divided by elapsed hours in
the selected period.

The test-data checkbox is off by default. Sample sessions and payments carry
`is_test_data = 1`, are excluded from normal reports, and are not shown in
customer dashboards, payment history, or customer receipt access. PDF and
Excel reports include the filtered revenue, occupancy, peak-hour, vehicle-type,
and slot-utilization breakdowns. Excel also includes detailed Sessions and
Paid Payments sheets.

For an existing ParkEase database with the Step 8 schema, back it up and run
`database/migrations/parkwise_step10_analytics.sql` once. It adds
`is_test_data` flags and report indexes to `parking_sessions` and `payments`.
New databases already include these fields in `database/schema.sql`. Do not
run this migration against the earlier legacy schema.

PhpSpreadsheet requires PHP's GD extension. In XAMPP, edit
`C:\xampp\php\php.ini`, enable the existing `extension=gd` line (remove a
leading semicolon if present), and restart Apache. Then install the Composer
dependencies from the project root:

```powershell
composer install
```

The local analytics seeder creates four completed sessions and matching Paid
payments per day for the 30 days before today, using existing vehicles,
active rates, and non-maintenance slots. It runs in a transaction, marks both
records as test data, does not alter slot statuses, and refuses to seed again
if test records already exist. Run it only on a local/test database:

```powershell
& 'C:\xampp\php\php.exe' app\cli\seed_analytics_demo.php
```

To test Step 10:

1. Apply the migration (or use a new Step 10 schema), install Composer
   dependencies, and sign in as an admin. Open **Reports and Analytics**.
2. Try Today, Last 7 days, Last 30 days, and a Custom range. Confirm the
   selected dates are preserved in both export links. Test a reversed or
   invalid custom range and confirm it is rejected.
3. Check that the normal view excludes test rows. Run the seeder on a local
   database, confirm analytics still excludes them by default, then enable
   **Include seeded test data** and verify the charts and totals change.
4. Confirm revenue ignores Pending, Failed, and Refunded payments and payments
   attached to non-Completed sessions. Mark a slot Maintenance in a disposable
   database and confirm it is excluded from the occupancy denominator.
5. Export PDF and Excel. Verify the selected date and test-data filters match
   the page. Excel should contain session details and only Paid payments from
   Completed sessions.
6. At a 360 px viewport, confirm charts resize without horizontal page
   overflow. Confirm a customer cannot open `analytics.php` or the export
   endpoint.

## Verification

Run the focused helper, fee-calculation, settings-validation, and role-routing
tests from the project root after enabling GD as described above:

```powershell
& 'C:\xampp\php\php.exe' tests\run.php
```

In phpMyAdmin, confirm all 11 table names above exist, then check the seeded
records:

```sql
SELECT vehicle_type, hourly_rate, is_active, is_sample FROM parking_rates;
SELECT setting_name, setting_value FROM system_settings;
SELECT COUNT(*) AS slot_count FROM parking_slots;
SELECT location_name, address, parking_type, opening_time, closing_time, status
FROM parking_locations;
```

`app/database.php` defines `database_connection()` rather than opening a
connection when included directly. Use this command to make and verify a
connection without printing credentials:

```powershell
& 'C:\xampp\php\php.exe' -r 'require getcwd() . DIRECTORY_SEPARATOR . "app" . DIRECTORY_SEPARATOR . "database.php"; echo database_connection()->query("SELECT 1")->fetchColumn(), PHP_EOL;'
```
