# PARKWISE

PARKWISE is a PHP/MySQL parking-management system. The database, shared PDO
connection, common includes, authentication, and role-protected dashboard
placeholders are in place. Parking operations and reporting are later steps.

## Project structure

  admin_locations.php  Admin location maps and lot-picture uploads
  admin_slots.php      Admin slot management and lot layout editor
  assets/
    css/app.css        Responsive PARKWISE styling
    js/                Admin navigation, map, and lot editor scripts
  uploads/lots/        Validated, randomly named location images
                       (uploaded pictures are git-ignored)
  ...                  Authentication, profile, and role dashboard pages
```text
app/
  database.php          Shared PDO connection
  bootstrap.php         Request/session bootstrap
  auth.php              Authentication and role helpers
  includes/
    header.php          Shared page header
    footer.php          Shared page footer
    helpers.php         Escaping, form, and CSRF helpers
  views/                Compatibility wrappers for existing page includes
  cli/create_admin.php  One-time local first-admin setup
database/
  schema.sql            PARKWISE's 11-table schema and sample records
  migrations/
    parkwise_archive_legacy.sql
config.example.php      Local database configuration template
config.local.php        Local credentials; git-ignored
public/                 Authentication, profile, and role dashboard pages
```

## Database setup

Start Apache and MySQL in XAMPP. In phpMyAdmin, select `parking_system` and
import `database/schema.sql`. It creates these tables:

`users`, `vehicles`, `parking_locations`, `parking_slots`, `parking_rates`,
`reservations`, `parking_sessions`, `qr_codes`, `payments`, `activity_logs`,
and `system_settings`.

The script seeds three hourly rates (Motorcycle PHP 20, Car PHP 40, SUV/Van
PHP 50) with `is_sample = 1`, one location with no real coordinates, and 20
available slots. Update the sample address and rates before using the system.

### Existing database created from the earlier project

Back up the database first. The archive migration preserves the previous
`users`, `parking_slots`, `parking_rates`, and `bookings` tables by renaming
them with a `legacy_` prefix. It does not merge old records into the new
Parkwise model.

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
   prompts for the password without echoing it. Sign in as that admin and use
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
`password_verify()`. Passwords must be at least 12 bytes and no more than 72
bytes so `PASSWORD_DEFAULT` bcrypt cannot silently ignore trailing input.

## Step 3: Admin locations and slots

The admin dashboard reads slot counts and sums only `Paid` payments created
today. The sidebar links to the dashboard, parking locations, parking slots,
and user management; later workflow items are visibly disabled until those
pages are built.

1. Sign in as an admin. Add or edit a location and enter both map coordinates
   (or leave both blank). Locations with coordinates show a Leaflet map using
   OpenStreetMap tiles, attribution, a marker, and a directions link.
2. Upload an optional JPG or PNG lot picture from the location card. The
   server checks the uploaded file's actual MIME type and size (maximum 5 MB),
   then stores it under a random filename in `public/uploads/lots/`. A
   placeholder lot illustration is used until a picture is uploaded.
3. Open **Parking Slots**, select a location, and add or edit slots. Slot
   numbers are unique within a location. Slots referenced by reservations or
   parking sessions cannot be deleted, preserving history.
4. In the lot layout editor, select a slot and drag a rectangle on the picture
   to place and size it; a tap uses the displayed width and height. Save the
   placement to store the center point and dimensions as percentages. On small
   screens, use **Zoom picture** and scroll the image to place slots precisely.

No schema change is needed for Step 3: `parking_locations` already has
coordinates and `image_path`, while `parking_slots` already has unique
location/slot numbering, slot type/status, and percentage placement columns.
For a database that has not yet been migrated to the PARKWISE schema, follow
the backup and one-time archive/import instructions under **Existing database
created from the earlier project** above.

## Verification

Run the focused helper and role-routing tests from the project root:

```powershell
& 'C:\xampp\php\php.exe' tests\run.php
```

In phpMyAdmin, confirm all 11 table names above exist, then check the seeded
records:

```sql
SELECT vehicle_type, hourly_rate, is_sample FROM parking_rates;
SELECT COUNT(*) AS slot_count FROM parking_slots;
SELECT location_name, address, latitude, longitude FROM parking_locations;
```

`app/database.php` defines `database_connection()` rather than opening a
connection when included directly. Use this command to make and verify a
connection without printing credentials:

```powershell
& 'C:\xampp\php\php.exe' -r 'require getcwd() . DIRECTORY_SEPARATOR . "app" . DIRECTORY_SEPARATOR . "database.php"; echo database_connection()->query("SELECT 1")->fetchColumn(), PHP_EOL;'
```
