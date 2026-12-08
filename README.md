# Parking System

Initial project scaffold for a PHP/MySQL parking system.

## Project structure

```text
app/                    PHP application code (added in later steps)
app/includes/            Shared PHP helpers (added in later steps)
database/schema.sql     MySQL tables, indexes, and default parking rate
public/                 Web root (pages added in later steps)
public/assets/css/      Stylesheets (added in later steps)
public/assets/js/       JavaScript (added in later steps)
tests/                  Focused project tests (added in later steps)
config.example.php      Local database configuration template
config.local.php        Your local database configuration (git-ignored)
```

## Step 1: Database schema

1. Start Apache and MySQL in XAMPP.
2. Open phpMyAdmin and import `database/schema.sql`.
3. If you prefer the MySQL command line, run this from XAMPP Shell:

   ```sh
   mysql -u root < database/schema.sql
   ```

The schema creates the `parking_system` database and its tables. It inserts
only the default editable parking rate; sample analytics data will be added
with the later seed-script step.

Copy `config.example.php` to `config.local.php` and enter your local database
credentials when application configuration is implemented. Do not commit
`config.local.php`.

No application pages or user flows are implemented in this initial step.
