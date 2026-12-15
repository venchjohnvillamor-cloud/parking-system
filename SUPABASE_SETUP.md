# Supabase setup

Supabase provides PostgreSQL, while ParkEase currently uses MySQL SQL. The
database and application must both be migrated before production use.

## 1. Create the project

1. Open <https://supabase.com/dashboard>.
2. Choose **New organization** if needed.
3. Choose **New project**.
4. Set the project name and a strong database password.
5. Choose the region closest to the Philippines.
6. Save the database password in a password manager. Do not commit or paste it
   into source files or chat.

## 2. Get connection settings

Open **Project Settings > Database**. For Vercel, prefer the pooled transaction
or session connection settings that Supabase provides for IPv4 environments.

Configure these Vercel environment variables:

```text
APP_ENV=production
APP_BASE_URL=/
DB_DRIVER=pgsql
DB_HOST=<Supabase pooler host>
DB_PORT=6543
DB_NAME=postgres
DB_USER=<Supabase database pooler username>
DB_PASSWORD=<Supabase database password>
DB_SSLMODE=require
VEHICLE_QR_SECRET=<exactly 64 hexadecimal characters>
FORCE_PASSWORD_CHANGE=false
```

Use port `5432` only for direct session mode. Use port `6543` only when the
selected Supabase pooler configuration supports it. The exact host and username
are shown in the Supabase dashboard for the selected connection mode.

## 3. Migration status

The PHP application now supports a `pgsql` PDO driver, but the existing MySQL
schema and SQL statements still need PostgreSQL equivalents.

Before opening the deployment to users:

- Convert ENUM and generated-column definitions to PostgreSQL types/checks.
- Replace backtick identifiers and MySQL date functions.
- Replace `ON DUPLICATE KEY` statements with `ON CONFLICT`.
- Replace `LAST_INSERT_ID()` usage with `RETURNING` or a PDO sequence lookup.
- Replace row locking if a PostgreSQL incompatible helper remains.
- Import the converted schema and create the first admin.
- Test reservations, overlap checks, payment, QR, and exports in Supabase.
