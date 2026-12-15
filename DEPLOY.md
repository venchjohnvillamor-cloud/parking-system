# InfinityFree deployment

## Build the package

From the project root in PowerShell, run:

```powershell
.\deploy\build.ps1
```

For an application installed below the domain root, pass the URL path where
`htdocs` will be served, for example:

```powershell
.\deploy\build.ps1 -BaseUrl /parking
```

The script creates `deploy/dist/htdocs`. It keeps application code, Composer
dependencies, configuration templates, and database files under
`deploy/dist/htdocs/private`.

If the local PHP CLI does not have GD enabled, the build warns and ignores only
Composer's `ext-gd` check. PDF receipts and current PDF/Excel reports are
covered by the export tests without GD; the hosted PHP build should still enable
GD if you later add image handling to spreadsheet exports.

## Configure and upload

1. In the InfinityFree control panel, create the database and note the exact
   database host, name, username, and password. The database host is not
   `localhost`.
2. Copy `deploy/dist/htdocs/private/config.example.php` to
   `deploy/dist/htdocs/private/config.local.php`.
3. Set `app.env` to `production` and `app.base_url` to `/` for the domain root,
   or the exact subfolder path used when building. Enter the database values
   from the hosting control panel under `database`, and set a unique
   64-character hexadecimal `security.vehicle_qr_secret`. Do not upload
   `config.local.php` to a public folder or commit it.
4. Upload the contents of `deploy/dist/htdocs` to the hosting web root. Keep
   its `private` directory in place; its `.htaccess` denies web access.
5. Import `private/database/schema.production.sql` into the empty database.
   The production schema intentionally has no database creation or selection
   statements.
6. Generate an admin password hash locally with
   `php tools/make_password_hash.php "<password>"`. Replace the placeholders
   in `private/database/create_first_admin.sql` with the admin name, email,
   and hash, then run that SQL against the new database.
7. Open the hosted site over HTTPS and sign in with the first admin account.

## Local checks

The source project remains at `http://localhost/parking-system/public/` and
uses local error output and plain HTTP. For a packaging check, rerun the build
script and confirm it reports the package counts and any PHP, JavaScript, or
HTML files larger than 1 MB.

Reservations expire during page loads that show or process reservations; no
cron job is required. The expiry CLI is an optional maintenance command.

# Vercel deployment

Vercel can serve this application as PHP, but it cannot access a local XAMPP
MySQL database. Provision a reachable MySQL or compatible database (for example
PlanetScale, TiDB, Railway, Aiven, or an external managed MySQL host), import
`database/schema.production.sql`, and create the first admin account.

In the Vercel project settings, add these environment variables:

```text
APP_ENV=production
APP_BASE_URL=
DB_HOST=<database host>
DB_NAME=<database name>
DB_USER=<database username>
DB_PASSWORD=<database password>
DB_CHARSET=utf8mb4
VEHICLE_QR_SECRET=<exactly 64 hexadecimal characters>
FORCE_PASSWORD_CHANGE=false
```

Do not set `APP_BASE_URL` to `/parking-system/public` on Vercel. Set it to an
empty value or `/`; Vercel serves the app from the domain root. The database
host must allow connections from Vercel and must not be `localhost` or
`127.0.0.1`.
