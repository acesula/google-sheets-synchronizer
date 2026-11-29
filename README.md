# Google Sheets Synchronizer

A Laravel app that imports Google Sheets into MySQL every day, driven by configuration instead of code.

Several spreadsheets can look alike but differ: columns in another order, extra columns, other header names. Each import is described by a **mapping** (spreadsheet → tab → DB table → columns), and the importer:

- matches sheet columns **by header name, not position**, so column order doesn't matter
- ignores sheet columns that aren't mapped
- can import **one tab into several tables**
- **creates the target table, and adds missing columns (`ALTER TABLE`) by itself** when a new column mapping is added
- runs **daily** through the Laravel scheduler, and on demand from the UI or the CLI
- logs every run (rows read and written, columns added, errors), and one broken spreadsheet never stops the others

An admin UI (Livewire + Flux) manages spreadsheets, tabs, mappings and columns, and shows the sync history.

**Stack:** PHP 8.5, Laravel 13, Livewire 4 / Flux, MySQL 8.4, `google/apiclient` (Sheets API v4, service account).

---

## Contents

1. [How it works](#how-it-works)
2. [Google API credentials](#google-api-credentials)
3. [Local setup](#local-setup)
4. [Configuring an import](#configuring-an-import)
5. [Running the sync](#running-the-sync)
6. [Deploying on Ubuntu](#deploying-on-ubuntu)
7. [Demo data](#demo-data)
8. [Project structure](#project-structure)

---

## How it works

```
spreadsheets 1──< sheet_tabs 1──< table_mappings 1──< column_mappings
     └──< sync_runs
```

| Table | Holds |
|---|---|
| `spreadsheets` | Google spreadsheet ID, name, active flag, last sync time |
| `sheet_tabs` | Which tabs to read, and the row the headers are in |
| `table_mappings` | Target DB table, sync mode, unique keys. **One tab can have several** (one per target table) |
| `column_mappings` | Sheet header → DB column, with data type (`string`, `text`, `integer`, `decimal`, `boolean`, `date`, `datetime`) |
| `sync_runs` | One row per spreadsheet per sync: status, rows read/written, columns added, error |

A sync of one spreadsheet does this:

1. Reads each active tab **once** from the Sheets API, as raw values: real numbers, and dates as serial numbers, so locale formatting like `€24,99` or `01/11/2026` doesn't matter.
2. Builds a `header → position` index. Headers are normalised, so `"Product Name"` matches `product_name`.
3. For each active table mapping of the tab:
   - **Schema sync:** create the table if it's missing, add any mapped column it doesn't have yet, and keep the upsert unique index in line with the mapping's keys. It only ever *adds*: columns are never dropped, renamed or retyped, so no data is lost.
   - **Build rows:** cast each value to its data type. Skip empty rows, rows with an empty required value, and rows with an empty unique key.
   - **Write** in chunks of 500, in a transaction, according to the sync mode:

| Mode | Behaviour |
|---|---|
| `upsert` | Insert new rows and update existing ones, recognised by the mapping's **unique keys** (e.g. `date` + `product_name`). Rows removed from the sheet stay in the table. |
| `replace` | Delete this sheet's rows from the table, then insert all of them again. The table mirrors the sheet exactly. |
| `append` | Always insert, duplicates included. |

Imported tables are prefixed with **`sheet_`** (the mapping says `sales`, the table is `sheet_sales`), so a mapping can never touch the app's own tables. Every imported table also gets these columns:

| Column | Meaning |
|---|---|
| `id` | Primary key |
| `source_spreadsheet_id` | Which spreadsheet the row came from (several sheets can feed one table) |
| `source_tab` | Which tab it came from |
| `synced_at` | When the row was last written |

Table and column names are validated against `^[a-z][a-z0-9_]{0,49}$` before any DDL runs.

---

## Google API credentials

The app reads sheets with a **service account**: a Google "robot" account with its own key file. No user login and no OAuth screen are needed, which suits a scheduled job.

1. **Create a Google Cloud project.** Open <https://console.cloud.google.com/>, use the project picker at the top, choose **New project**, give it a name and create it.
2. **Enable the Sheets API.** Go to **APIs & Services → Library**, search for **Google Sheets API**, and click **Enable**.
3. **Create a service account.** Go to **IAM & Admin → Service Accounts → Create service account**. Give it a name (e.g. `sheets-reader`) and click **Done**. It doesn't need any project roles.
4. **Create a key.** Open the service account, go to **Keys → Add key → Create new key**, choose **JSON**, and click **Create**. A `.json` file downloads. Keep it secret: anyone with this file can act as the account.
5. **Put the key in the project** at:
   ```
   storage/app/google/service-account.json
   ```
   This folder is git-ignored. To keep the key somewhere else, set `GOOGLE_SERVICE_ACCOUNT_JSON` in `.env` (a path relative to the project root).
6. **Share each spreadsheet with the service account.** Open the sheet, click **Share**, add the service account's email (the `client_email` field in the JSON, like `sheets-reader@your-project.iam.gserviceaccount.com`) as **Viewer**, and untick "Notify people". The app only asks for read-only access.

To check that it works:

```bash
php artisan sheets:test "https://docs.google.com/spreadsheets/d/<id>/edit"
```

This prints the tab names and the first rows. A `403` error means the sheet isn't shared with the service account. A `404` means the ID is wrong.

The "Add spreadsheet" dialog in the UI also shows the service account email, and checks access before it saves.

---

## Local setup

Requirements: PHP 8.5 (with `pdo_mysql`), Composer, Node 22+, MySQL 8.4.

```bash
git clone https://github.com/acesula/google-sheets-synchronizer.git
cd google-sheets-synchronizer

composer install
cp .env.example .env
php artisan key:generate
```

Edit `.env` to use MySQL (the example file defaults to SQLite):

```dotenv
DB_CONNECTION=mysql
DB_HOST=127.0.0.1
DB_PORT=3306
DB_DATABASE=google_sheets_synchronizer
DB_USERNAME=root
DB_PASSWORD=

GOOGLE_SERVICE_ACCOUNT_JSON=storage/app/google/service-account.json
SHEETS_SYNC_TIME=03:00
```

Create the database, put the Google key in place (see above), then:

```bash
php artisan migrate --seed   # config tables + demo mappings + admin user
npm install && npm run build
composer dev                 # starts the dev processes (app server, Vite, ...)
```

Open the app (`http://localhost:8000`, or `http://google-sheets-synchronizer.test` with Laravel Herd) and log in:

| Email | Password |
|---|---|
| `admin@example.com` | `password` |

Public registration is disabled, so the seeded user is the admin. Change the password under **Settings → Security**.

Run the tests with:

```bash
php artisan test
```

---

## Configuring an import

Everything is done in the UI under **Spreadsheets**:

1. **Add spreadsheet.** Paste the sheet URL (or just its ID) and give it a name.
2. **Add tab.** Pick the tab from the dropdown (read from Google) and set the header row (usually `1`).
3. **Add mapping.** Choose the target table name (e.g. `sales`) and the sync mode. New mappings start **inactive**.
4. **Add columns** in the mapping editor:
   - pick the sheet column (the dropdown shows the sheet's real headers)
   - enter the DB column name (it's suggested from the header)
   - choose the data type
   - choose whether empty values are allowed (if not, rows with an empty cell there are skipped)
5. For `upsert`, tick the **unique keys**, then switch the mapping **Active** and save.

The example from the task:

| Sheet column | DB column | Type |
|---|---|---|
| `date` | `date` | date |
| `product_name` | `name` | string |
| `price` | `product_price` | decimal |
| `amount` | `amount` | integer |

…with target table `sales` and unique keys `date` + `name`.

**Rules that keep the data consistent:**

- **All mappings into the same table must use the same unique keys.** They share one unique index, and the UI rejects different keys.
- **Adding a column mapping adds the column on the next sync** (`ALTER TABLE ... ADD COLUMN`). The run's details show what was added.
- **Removing a column mapping keeps the DB column and its data.** Changing a type doesn't retype an existing column.
- **Renaming a mapping's target table creates a new table** on the next sync. The old one is kept.
- **Deleting a spreadsheet, tab or mapping deletes its configuration only.** Imported data stays.

---

## Running the sync

| How | What |
|---|---|
| **Daily schedule** | `sheets:sync` runs every day at `SHEETS_SYNC_TIME` (default `03:00`), defined in `routes/console.php`. It runs `withoutOverlapping()`, so a slow run never starts twice. |
| **CLI** | `php artisan sheets:sync` syncs all active spreadsheets. `php artisan sheets:sync 2`, or `php artisan sheets:sync "<sheet URL>"`, syncs one, even if it's paused. Prints a result table and exits non-zero if anything failed. |
| **UI** | **Sync all now** on the dashboard, or **Sync now** per spreadsheet. |

The schedule needs Laravel's scheduler to run every minute:

- **locally:** `php artisan schedule:work`
- **on a server:** a cron entry, which `setup.sh` adds (see below)

`php artisan schedule:list` shows the next run.

Every run is listed under **Sync runs**: status, duration, rows read/written, columns added, and the error message if it failed. Failures are also written to `storage/logs/laravel.log`. The dashboard shows failed syncs from the last 24 hours.

> **Note:** "Sync now" in the UI runs inside the web request. That's fine for sheets of this size. For very large sheets it would move to a queued job.

---

## Deploying on Ubuntu

`setup.sh` installs and configures everything on a fresh **Ubuntu 24.04** server in one go:

```bash
curl -O https://raw.githubusercontent.com/acesula/google-sheets-synchronizer/main/setup.sh
sudo bash setup.sh /path/to/service-account.json
```

The key file argument is optional. Without it, copy the key to `/var/www/google-sheets-synchronizer/storage/app/google/service-account.json` afterwards. At the end the script prints the app URL and the login.

**Running it again is safe.** It pulls the latest code and rebuilds, keeping the existing `.env` and database password.

### What the script does

It automates the same steps as the [local setup](#local-setup), plus the three things a server needs that a local tool like Herd normally handles: a web server config, file permissions for the web user, and a cron job for the daily sync.

1. **Installs the software** with `apt`:
   - PHP 8.5 and its extensions, from the `ondrej/php` package source, because Ubuntu's own PHP is older
   - Node 22, from NodeSource
   - MySQL, Nginx (the web server) and Composer
2. **Gets the code** into `/var/www/google-sheets-synchronizer`: `git clone` the first time, `git pull` after that.
3. **Creates `.env`** from `.env.example`. It switches it to production and MySQL, and generates a **random database password**.
4. **Creates the database and its user** in MySQL. It uses `IF NOT EXISTS`, so it's safe to repeat.
5. **Installs the Google key** into `storage/app/google/`, if one was passed.
6. **Builds the app:**
   - `composer install --no-dev`
   - `php artisan key:generate` (first run only)
   - `npm ci && npm run build`
7. **Migrates and seeds** the database, then caches config and routes (`php artisan optimize`).
8. **Sets permissions.** On a server, PHP runs as the user `www-data`, which must be able to write logs and cache into `storage/` and `bootstrap/cache/`.
9. **Configures Nginx** to serve the `public/` folder on port 80 and send requests to Laravel's `index.php` through PHP-FPM. It tests the config before reloading.
10. **Adds a cron job.** Every minute it runs `php artisan schedule:run`, and Laravel then starts `sheets:sync` at the configured daily time.

**Notes:**
- **MySQL version:** Ubuntu 24.04's own MySQL package is **8.0**. The app works the same on 8.0 and 8.4.
- **The repository must be public** for `git clone` to work without credentials.
- **No HTTPS:** the site is served over plain HTTP on the server's IP. For a domain with HTTPS, add a `server_name` and run `certbot --nginx`.
- **Change the seeded admin password** after the first login.

---

## Demo data

`php artisan db:seed` adds three demo spreadsheets, **"Sales – Store A/B/C"**, each with a `Sales` tab whose columns are in a different order:

| Store | Columns | Shows |
|---|---|---|
| A | date, product_name, price, amount | Also mapped to a second table `products` (**one tab → two tables**) |
| B | product_name, amount, date, price, **category** | `category` is mapped, so the column is **added to `sheet_sales` automatically** on the first sync |
| C | price, date, product_name, amount, **discount** | `discount` is **not** mapped (extra columns are ignored) |

**To see the automatic `ALTER TABLE`:**
1. Open **Spreadsheets → Sales – Store C → sheet_sales**.
2. Add the column `discount` (decimal) and save.
3. Click **Sync now**.

The run shows `Columns added: sheet_sales.discount`, and the dashboard shows the table.

Sheets:
- [Sales – Store A](https://docs.google.com/spreadsheets/d/1GoQGIe6EXlmZtrJBeLCcBfeyETVmbyd73HR50RjMt6M)
- [Sales – Store B](https://docs.google.com/spreadsheets/d/1YqlHApnQiGgK_GDNsEFlvSOsI6sl4Q1AYTzaErJX_vU)
- [Sales – Store C](https://docs.google.com/spreadsheets/d/1IwWxwfId4GYn7_6D-6iFNy5yzxtnKysl0xabf24hKXU)

The demo sheets are shared with the original service account. To run the demo with your own Google credentials, copy them (**File → Make a copy**), share the copies with your service account, and add them in the UI. You can also update the IDs in `database/seeders/SheetConfigSeeder.php`.

---

## Project structure

```
app/
  Console/Commands/SheetsSync.php      sheets:sync – run the import
  Console/Commands/SheetsTest.php      sheets:test – check access to one sheet
  Enums/                               DataType, SyncMode, SyncStatus
  Models/                              Spreadsheet, SheetTab, TableMapping, ColumnMapping, SyncRun
  Services/Google/GoogleSheetsClient   thin wrapper around the Sheets API
  Services/Sync/SchemaSynchronizer     create table / add columns / unique index
  Services/Sync/SpreadsheetImporter    read → map by header → cast → write → log
database/migrations/                   config tables
database/seeders/SheetConfigSeeder     demo spreadsheets and mappings
resources/views/pages/                 Livewire pages: dashboard, spreadsheets, mappings, sync runs
routes/console.php                     daily schedule
setup.sh                               one-shot Ubuntu server setup
```
