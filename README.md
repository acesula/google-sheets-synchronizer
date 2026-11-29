# Google Sheets Synchronizer

Imports Google Sheets into MySQL once a day. What gets imported, and where it goes, is configured in the database through an admin UI, not in code.

The sheets this was built for look similar but aren't identical: the columns can be in a different order, and some sheets have extra columns. So the importer finds columns by their header name instead of their position. Columns that aren't mapped are ignored, one tab can be imported into more than one table, and when you map a new column, the importer adds it to the table (`ALTER TABLE`) on the next sync.

Built with PHP 8.5, Laravel 13, Livewire 4 with Flux, MySQL 8.4 and the official `google/apiclient` package (Sheets API v4).

## Contents

- [How it works](#how-it-works)
- [Design decisions](#design-decisions)
- [Google API credentials](#google-api-credentials)
- [Local setup](#local-setup)
- [Configuring an import](#configuring-an-import)
- [Running the sync](#running-the-sync)
- [Deploying on Ubuntu](#deploying-on-ubuntu)
- [Demo data](#demo-data)
- [Project structure](#project-structure)

## How it works

The configuration lives in five tables:

- `spreadsheets` - the Google spreadsheets to read (Google ID, name, active flag)
- `sheet_tabs` - which tabs of each spreadsheet to import, and which row has the headers
- `table_mappings` - which database table a tab goes into, the sync mode and the unique keys. A tab can have several mappings, one per target table.
- `column_mappings` - which sheet column goes into which database column, and its type (`string`, `text`, `integer`, `decimal`, `boolean`, `date` or `datetime`)
- `sync_runs` - a log entry for every sync of a spreadsheet: status, rows read and written, columns added, warnings and errors

When a spreadsheet is synced, the importer:

1. Reads each active tab from the Sheets API once. It asks for raw values, so numbers come back as numbers and dates as serial numbers. That way the sheet's locale formatting (like `24,99` or `01/11/2026`) doesn't matter.
2. Builds an index from header name to column position. Header names are normalised, so `Product Name` and `product_name` match.
3. For each active mapping of the tab, it:
   - creates the target table if it doesn't exist yet, and adds any mapped column the table doesn't have. It never drops, renames or changes existing columns.
   - converts each cell to the column's type. Empty rows are skipped, as are rows where a required value or a unique key is empty.
   - writes the rows in chunks of 500, inside a transaction.

How rows are written depends on the mapping's sync mode:

- `upsert` inserts new rows and updates existing ones. Existing rows are recognised by the mapping's unique keys, for example `date` + `product_name`. Rows deleted from the sheet stay in the table.
- `replace` deletes the sheet's rows from the table and inserts them all again, so the table always matches the sheet.
- `append` inserts every row on every sync, duplicates included.

Imported tables get a `sheet_` prefix: a mapping to `sales` writes into `sheet_sales`. Besides the mapped columns, every imported table has `id`, `source_spreadsheet_id`, `source_tab` and `synced_at`. The two `source_` columns record which sheet a row came from, since several spreadsheets can feed the same table.

## Design decisions

- **Service account instead of OAuth.** The sync runs unattended at night, so there's no user who could log in. A service account only needs its key file and read access to the sheets.
- **Matching by header, not position.** This is what makes the different column orders work. The mapping only ever says "the column called `price`".
- **Config in the database.** The task allowed a config file or a table. Tables let the admin UI edit everything, and the importer can load it all with a few queries.
- **Upsert by default.** The sync runs every day over the same rows, so plain inserts would create duplicates. Upsert updates rows it has already seen. It needs a real unique index, which the schema synchronizer creates from the mapping's keys.
- **The schema is only ever extended.** Dropping or retyping columns automatically in a nightly job could lose data, so the synchronizer only creates tables and adds columns.
- **The `sheet_` prefix** means a mapping can never write into the app's own tables like `users` or `jobs`. Table and column names are also checked (lowercase letters, numbers and underscores, max 50 characters) before they are used in SQL.

## Google API credentials

The app reads the sheets with a Google service account, which is an account with its own key file instead of a password.

1. Open the [Google Cloud console](https://console.cloud.google.com/) and create a new project.
2. Go to APIs & Services > Library, search for "Google Sheets API" and enable it.
3. Go to IAM & Admin > Service Accounts and create a service account, for example `sheets-reader`. It doesn't need any roles.
4. Open the service account, go to Keys > Add key > Create new key and choose JSON. A `.json` file is downloaded. Keep it private, since anyone with this file can use the account.
5. Save the file in the project as `storage/app/google/service-account.json`. That folder is ignored by git. If you want to keep it somewhere else, set `GOOGLE_SERVICE_ACCOUNT_JSON` in `.env` to its path, relative to the project root.
6. Share every spreadsheet you want to import with the service account's email address, as Viewer. The address is the `client_email` field in the JSON file and looks like `sheets-reader@your-project.iam.gserviceaccount.com`.

To check that a sheet can be read:

```bash
php artisan sheets:test "https://docs.google.com/spreadsheets/d/<id>/edit"
```

It prints the tab names and the first few rows. Error 403 means the sheet isn't shared with the service account, and 404 means the ID is wrong. The "Add spreadsheet" dialog in the UI shows the service account's email and runs the same check before saving.

## Local setup

You need PHP 8.5 with `pdo_mysql`, Composer, Node 22 or newer, and MySQL 8.4.

```bash
git clone https://github.com/acesula/google-sheets-synchronizer.git
cd google-sheets-synchronizer
composer install
cp .env.example .env
php artisan key:generate
```

`.env.example` uses SQLite, so change the database settings in `.env` to MySQL:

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

Create the database and add the Google key file (see above), then:

```bash
php artisan migrate --seed
npm install && npm run build
composer dev
```

The seeder creates the demo mappings and an admin user. `composer dev` starts the app server, a queue worker and Vite. Open `http://localhost:8000` (or `http://google-sheets-synchronizer.test` with Laravel Herd) and log in with `admin@example.com` / `password`. Registration is turned off, so this is the only account. You can change its password under Settings > Security.

Tests run with `php artisan test`.

## Configuring an import

Everything is set up in the UI, starting from the Spreadsheets page:

1. Add the spreadsheet by pasting its URL or ID.
2. Add the tab you want to import. The dropdown lists the tabs found in the sheet. The header row is usually 1.
3. Add a mapping for the tab: the name of the target table and the sync mode. A new mapping starts inactive.
4. In the mapping editor, add the columns. The sheet column dropdown lists the sheet's actual headers, and the database column name is filled in from the header, but you can change it. Pick a type for each column, and untick "Empty values allowed" for columns that must always have a value.
5. For upsert, tick the unique keys. Then make the mapping active and save.

The example from the task would look like this, with target table `sales` and unique keys `date` and `name`:

| Sheet column | DB column | Type |
|---|---|---|
| `date` | `date` | date |
| `product_name` | `name` | string |
| `price` | `product_price` | decimal |
| `amount` | `amount` | integer |

Some things to know:

- All mappings that write into the same table must use the same unique keys, because they share one unique index. The mapping editor won't save otherwise.
- A new column mapping is added to the table on the next sync, and the sync run lists the added columns.
- Removing a column mapping keeps the column and its data in the table. Changing a mapping's type doesn't change an existing column.
- A new column in the sheet is ignored until it's mapped. The mapping editor lists the headers that aren't mapped yet.
- If a mapped column is missing from the sheet (deleted or renamed), it's skipped and the sync run gets a warning. In upsert mode the values already in the table are kept, so deleting a column in the sheet by mistake doesn't wipe the data. In replace and append mode the column is left empty for that sheet's rows. If the missing column is a unique key or a required column, the sync fails, because the rows can't be written correctly without it.
- Renaming a mapping's target table creates a new table on the next sync. The old table is kept.
- Deleting a spreadsheet, tab or mapping only deletes the configuration. Imported data stays in the tables.

## Running the sync

There are three ways to start a sync:

- The scheduler runs `sheets:sync --queue` every day at `SHEETS_SYNC_TIME` (03:00 by default, set in `routes/console.php`). This queues one job per active spreadsheet.
- The "Sync all now" button on the dashboard and "Sync now" on each spreadsheet also queue jobs. The run shows up as queued, then running, and the page refreshes every few seconds until it's finished.
- `php artisan sheets:sync` runs the sync directly in the terminal and prints a summary. It exits with an error code if any spreadsheet failed. You can pass a spreadsheet's ID or URL to sync just that one, even if it's paused, and `--queue` to queue jobs instead.

The jobs (`App\Jobs\SyncSpreadsheet`) use Laravel's database queue. A few details:

- A spreadsheet can't be queued twice. While a sync is queued or running, "Sync now" just says so. A sync that has been pending for more than 30 minutes is treated as stuck (for example after a worker crash) and no longer blocks new ones.
- A job runs only once. The importer already saves errors on the sync run, so a retry would only repeat the same error. If the job itself fails, for example on a timeout, the run is marked as failed.
- The job timeout is 80 seconds, which has to stay below the queue's `retry_after` (90 seconds, `DB_QUEUE_RETRY_AFTER`). Very large sheets would need both raised.

Two processes have to keep running for this:

- the scheduler: `php artisan schedule:work` locally, or a cron entry on a server
- a queue worker: started by `composer dev`, or `php artisan queue:work`. On a server it runs as a systemd service.

`setup.sh` sets up both on a server. Without a worker, the jobs stay in the `jobs` table and the runs stay queued.

All runs are listed on the Sync runs page, with their status, duration, row counts, added columns, warnings and errors. Errors are also logged to `storage/logs/laravel.log`, and the dashboard shows how many syncs failed in the last 24 hours.

## Deploying on Ubuntu

`setup.sh` sets up the app on a fresh Ubuntu 24.04 server:

```bash
curl -O https://raw.githubusercontent.com/acesula/google-sheets-synchronizer/main/setup.sh
sudo bash setup.sh /path/to/service-account.json
```

The key file is optional. You can also copy it to `/var/www/google-sheets-synchronizer/storage/app/google/service-account.json` later. When it's done, the script prints the URL and the login. You can run it again to update: it pulls the latest code and rebuilds, and keeps the existing `.env` and database password.

The script does the same steps as the local setup, plus the parts that Herd and `composer dev` take care of locally: the web server, file permissions, the queue worker and the scheduler. In order, it:

1. Installs PHP 8.5 (from the `ondrej/php` PPA, because Ubuntu's own PHP is older), Node 22, MySQL, Nginx and Composer.
2. Clones the repository into `/var/www/google-sheets-synchronizer`, or pulls if it's already there.
3. Creates `.env` from `.env.example`, set to production and MySQL, with a random database password.
4. Creates the database and a database user.
5. Copies the Google key file into place, if you passed one.
6. Installs the Composer and npm packages, generates the app key and builds the frontend.
7. Runs the migrations and the seeder, and caches the config and routes.
8. Gives the `www-data` user (which PHP runs as) write access to `storage/` and `bootstrap/cache/`.
9. Configures Nginx to serve `public/` on port 80 through PHP-FPM.
10. Creates a systemd service, `google-sheets-synchronizer-queue`, that keeps a queue worker running and restarts it if it crashes. `systemctl status google-sheets-synchronizer-queue` shows whether it's running.
11. Adds a cron entry that runs `php artisan schedule:run` every minute, which is how Laravel's scheduler gets triggered.

A few notes:

- Ubuntu 24.04 comes with MySQL 8.0 rather than 8.4, which works the same for this app.
- The repository has to be public, otherwise `git clone` asks for credentials.
- The site runs on plain HTTP on the server's IP. For a domain with HTTPS, add a `server_name` to the Nginx config and run `certbot --nginx`.
- Change the admin password after the first login.

## Demo data

The seeder adds three demo spreadsheets, "Sales – Store A", "Sales – Store B" and "Sales – Store C". Each has a `Sales` tab with the columns in a different order:

- Store A has `date, product_name, price, amount`. Its tab is also mapped to a second table, `products`, to show one tab feeding two tables.
- Store B has `product_name, amount, date, price, category`. `category` is mapped, so the first sync adds that column to `sheet_sales`.
- Store C has `price, date, product_name, amount, discount`. `discount` isn't mapped, so it's ignored.

To see a column being added: open Store C's `sheet_sales` mapping, add `discount` as a decimal column, save and click "Sync now". The sync run then shows `Columns added: sheet_sales.discount`.

The sheets:

- [Sales – Store A](https://docs.google.com/spreadsheets/d/1GoQGIe6EXlmZtrJBeLCcBfeyETVmbyd73HR50RjMt6M)
- [Sales – Store B](https://docs.google.com/spreadsheets/d/1YqlHApnQiGgK_GDNsEFlvSOsI6sl4Q1AYTzaErJX_vU)
- [Sales – Store C](https://docs.google.com/spreadsheets/d/1IwWxwfId4GYn7_6D-6iFNy5yzxtnKysl0xabf24hKXU)

They're shared with my service account. To try the demo with your own credentials, make a copy of each sheet (File > Make a copy), share the copies with your service account, and add them in the UI, or put their IDs in `database/seeders/SheetConfigSeeder.php`.

## Project structure

```
app/Console/Commands/SheetsSync.php           sheets:sync command
app/Console/Commands/SheetsTest.php           sheets:test command
app/Jobs/SyncSpreadsheet.php                  queued sync of one spreadsheet
app/Enums/                                    DataType, SyncMode, SyncStatus
app/Models/                                   Spreadsheet, SheetTab, TableMapping, ColumnMapping, SyncRun
app/Services/Google/GoogleSheetsClient.php    wrapper around the Sheets API
app/Services/Sync/SchemaSynchronizer.php      creates tables, adds columns, keeps the unique index
app/Services/Sync/SpreadsheetImporter.php     reads, maps, casts and writes the rows
database/seeders/SheetConfigSeeder.php        demo spreadsheets and mappings
resources/views/pages/                        the admin pages (Livewire)
routes/console.php                            daily schedule
setup.sh                                      Ubuntu server setup
```
