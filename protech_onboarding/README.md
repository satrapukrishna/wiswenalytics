# Protech Device Onboarding & Sensor Monitoring (Wenalytics module)

A self-contained module inside Wenalytics (Coordinate 3). It reads devices and sensor readings from the Protech
ClientDataService into the **NIFT Mumbai BMS table structure** (`{prefix}newbms_*`) and offers:

- onboarding by store code;
- category, device type and sensor management;
- cron sync every 2 or 5 minutes;
- a sensor monitor (today, 7/15/30 days, custom range);
- reports, Excel export and sync logs.

It does not use or change CodeIgniter code. Login comes from the Wenalytics session, which is read only and never written.

## Requirements
- PHP 7.3+ with `pdo_mysql`, `curl`, `json` and `zip` (ZipArchive, for Excel).
- MySQL 5.7+/8.0 or MariaDB 10.3+ (JSON functions are used for daily reading counts).
- Apache with `mod_rewrite`. The module's own `.htaccess` keeps the Wenalytics/CI rewrite away from this folder and
  blocks `config/`, `database/`, `core/`, `models/`, `libraries/` and `logs/`.

## Client table prefix
Every table name is `{table_prefix}` + a NIFT base name, for example with `nift_`:
`nift_newbms_devices`, `nift_newbms_device_sensors`, `nift_newbms_device_sensor_logs_today`, …

- The prefix is set in **`config/client.php`** (git-ignored; copy `config/client.example.php`):
  ```php
  return [
      'client_code'  => 'nift',         // label only (logs, Excel file names)
      'client_name'  => 'NIFT Mumbai',  // shown in the header
      'table_prefix' => 'nift_',
  ];
  ```
- **Allowed:** a letter, then letters/digits, ending in `_`, at most 33 characters (`nift_`, `abc_`, `MAfzjAaP_`).
  Anything else stops the module and the installer with a clear message. Case matters on Linux servers, so an
  existing tenant prefix must be written exactly as its tables are named.
- No PHP file names a table directly. Queries use logical names (`{sensors}`, `{logs_today}`, …) that
  `core/Schema.php` maps to the base names; `core/Database.php` adds the prefix. An unknown `{name}` throws.
- Several clients can share one database with different prefixes. Their data and their MySQL locks are separate.

### Tables
| Table (`{prefix}` + …) | Purpose | Origin |
|---|---|---|
| `newbms_vendors` | vendor row `PROTECH` | NIFT |
| `newbms_vendor_storecodes` | store codes | NIFT |
| `newbms_categories`, `newbms_devicetypes` | categories and device types | NIFT |
| `newbms_devices`, `newbms_device_meterdetails` | devices and meter identity | NIFT |
| `newbms_device_sensor_types`, `newbms_device_sensors` | sensor types; sensors with mapping (type, UOM, multiplier, thresholds, exclude, active) | NIFT |
| `newbms_device_sensor_logs_today` | raw readings (with the `BatchID` of the Protech call) | NIFT |
| `newbms_device_sensor_logs_daily` | one row per sensor per day | NIFT |
| `newbms_api_pull_batches` | one row per Protech call (request, HTTP code, records, error) | NIFT |
| `newbms_api_raw_payloads` | raw Protech JSON, only when `cron.store_raw_payloads` is on | NIFT |
| `newbms_cronlogs` | errors (TaskName `ProtechSync:*`) | NIFT |
| `newbms_protech_stores` | per store: sync/rollup switches, name, last sync | this module |
| `newbms_protech_sync_runs` | sync/rollup/purge runs with counts | this module |
| `newbms_protech_cron_runs` | cron executions | this module |
| `newbms_protech_migrations` | applied schema migrations (version history) | this module |
| `newbms_protech_dummy_devices`, `…_dummy_sensors`, `…_virtual_mappings`, `…_dummy_readings` | dummy devices and virtual sensors (simulation only, migration 0002) | this module |

The NIFT tables are column-for-column the NIFT Mumbai definitions. Like NIFT there are no foreign keys; relations
are kept by IDs, unique keys and transactions. The installer never ALTERs or DROPs a table.

NIFT conventions the module follows: thresholds of 0 mean "not set"; the latest reading is read from the today
log at `LastTxnDate` (falling back to the daily `LatestValue`); `CreatedBy`/`UpdatedBy` hold the Wenalytics
`user_id` (0 for local logins and the cron).

## Install
1. **Configure.** These files are git-ignored. Never put real credentials in the `.example` files.
   - `config/client.example.php` → `config/client.php`: client name and table prefix (see above).
   - `config/database.example.php` → `config/database.php`: host, port, database name, user, password.
   - `config/api_config.example.php` → `config/api_config.php`: Protech user id, username and password.
   - Optional: `config/app_config.local.php` returns an array that is merged over `config/app_config.php`, e.g.
     ```php
     <?php return ['cron' => ['interval_minutes' => 2], 'auth' => ['allowed_user_ids' => [27]]];
     ```
2. **Create the tables** (the database must exist; safe to run again):
   ```
   php database/install.php            # create missing tables, seed empty reference tables
   php database/install.php --check    # only verify, change nothing (exit 1 if something is missing)
   php database/install.php --sql > install_nift_.sql   # rendered SQL for phpMyAdmin / a DBA
   ```
   - Options: `--prefix=abc_` and `--database=name` override `client.php` / `database.php` for one run.
   - Structure comes from the migrations in `database/migrations/` (see "Schema changes and deployment"). On a new
     prefix all of them are applied.
   - Existing `{prefix}newbms_*` tables are kept. They are checked for the columns and unique keys the module
     needs; if one is missing the installer lists it and stops without changing anything. On an existing
     installation only the baseline runs; later migrations are applied with `migrate.php` (with a backup).
   - Reference data (vendor `PROTECH`, categories, device types, sensor types from `database/seed.sql`) is only
     inserted into **empty** tables, so an existing client's own data is never touched.
3. **Make `logs/` writable** by both the web server and the cron user. It holds the token cache and the app, cron
   and error logs.
4. **Schedule the cron every minute.** `cron.interval_minutes` (2 or 5) decides when a run is actually due, so you
   can change the interval without editing the schedule.
   - Linux: `* * * * * php /path/to/wiswenalytics/protech_onboarding/cron/protech_sync_cron.php --quiet`
   - Windows/XAMPP: create a Task Scheduler task that runs every minute:
     `C:\xampp\php\php.exe C:\xampp\htdocs\wiswenalytics\protech_onboarding\cron\protech_sync_cron.php --quiet`
   - Only if you use dummy devices, also schedule `cron/dummy_snapshot_cron.php --quiet` every minute (records
     their values every `dummy.snapshot_minutes`). It is a separate job and never touches the Protech sync.
5. **Open the module.** Log in to Wenalytics as superadmin and click **Protech Devices** in the left menu, or open
   `/<wenalytics>/protech_onboarding/`.

## Another server or another client
1. Copy the `protech_onboarding/` folder (without `logs/*`).
2. Fill in `config/client.php` (new prefix), `config/database.php` and `config/api_config.php`.
3. Run `php database/install.php`, then schedule the cron.
4. Optional: copy the configuration from an existing installation (see "Configuration export / import").

To move data with it, dump the `{prefix}newbms_*` tables (see "Backup and restore") and import them on the new
server before running the installer; it will find them and only verify.

## Schema changes and deployment
Structure changes are **versioned migrations** in `database/migrations/` (`NNNN_description.php|sql`, how to write
one: [database/migrations/README.md](database/migrations/README.md)). The number is the schema version; applied
versions are recorded per prefix in `{prefix}newbms_protech_migrations`. `database/tables.sql` is the frozen
version 1 and is never edited.

**Deploying code with new migrations to a server:**
1. Copy the code (same as any update).
2. `php database/migrate.php status` - schema version vs code version, pending list.
3. `php database/migrate.php check` - compatibility, changes nothing: MySQL >= 5.7.8 / MariaDB >= 10.3, DB privileges,
   required columns and unique keys, applied files unchanged (checksum), database not ahead of the code.
4. **Back up** (next section), or let the tool do it: `--backup-dir=PATH`.
5. `php database/migrate.php up --backup-dir=/var/backups/protech` (add `--allow-shared` when the pending list
   contains `shared` migrations and the change to the NIFT tables is agreed). Use `--dry-run` to preview and
   `--to=N` to stop at a version.

Rules the runner enforces:
- existing records are always kept: no DROP, TRUNCATE or RENAME, no narrowing column changes, no NOT NULL column
  without DEFAULT on a filled table, no UNIQUE index over duplicate rows;
- shared NIFT tables (`newbms_*` outside `newbms_protech_*`) only get new columns and indexes, and only with
  `--allow-shared`; without it those migrations are SKIPPED and shown again on every run;
- a failed migration stops the run, is recorded as FAILED and is retried by the next `up` (the helpers are
  re-runnable); two runs for the same prefix cannot overlap.

For DBAs without PHP access, `php database/migrate.php sql` prints the pending `.sql` migrations rendered for the
prefix, including the history insert. The **Database** page in the module shows the same status read-only, and the
dashboard warns while migrations are pending.

### Backup and restore
`up` asks for a backup before changing existing tables. Dump only this client's tables:
```
# Linux
mysqldump --single-transaction -h HOST -u USER -p DBNAME $(mysql -N -h HOST -u USER -p -e \
  "SELECT table_name FROM information_schema.tables WHERE table_schema='DBNAME' AND table_name LIKE 'nift\_newbms\_%'") > backup_nift.sql
# Windows / XAMPP (migrate.php up prints this command with the table list filled in)
C:\xampp\mysql\bin\mysqldump.exe --single-transaction -u root -p DBNAME nift_newbms_vendors nift_newbms_devices ... > backup_nift.sql
# Restore
mysql -h HOST -u USER -p DBNAME < backup_nift.sql
```
`--backup-dir=PATH` runs `mysqldump` itself (found on PATH or in `C:\xampp\mysql\bin`; the password is passed via
the environment, not the command line) and names the file `<db>_<prefix>_v<version>_<date>.sql`. Raw reading tables
make the dump large; keep enough disk space.

## Configuration export / import
Separate from schema migrations and from reading/sync data. Moves **categories, device types, sensor types and the
sensor mapping** (type, UOM, multiplier, thresholds, exclude, active) between servers or clients:
```
php database/config_transfer.php export --out=nift_config.json [--sections=categories,device_types] [--store=0003]
php database/config_transfer.php import nift_config.json                               # dry run: new / same / different / not found
php database/config_transfer.php import nift_config.json --apply                       # insert new items only
php database/config_transfer.php import nift_config.json --apply --update-existing     # also overwrite different items
```
- Matching is by codes, never IDs: `CategoryCode`, `DeviceTypeCode`, `SensorTypeCode`; sensors by store code +
  meter identity + sensor name + line. So a file works across servers and prefixes.
- Nothing is ever deleted. Existing items are only changed with `--update-existing`, and the differences are listed.
- Sensors are never created by an import - onboard the store first; sensors missing on the target are reported as
  "not found".
- A file from a newer schema version is refused (run `migrate.php up` first). Writes happen in one transaction.
- The same export can be downloaded from the **Database** page.

### Using an existing NIFT BMS tenant
Point `database.php` at the tenant's database and set `table_prefix` to its prefix (e.g. `MAfzjAaP_`). The
installer then only adds the missing API-log tables and the three `newbms_protech_*` tables.
- The tenant's stores, devices and sensors appear in the module immediately.
- Store codes that existed before the module are listed with **sync and rollup off**, so the NIFT BMS cron and this
  module do not pull the same store twice. Switch them on in the dashboard only if this module should take over.

## Access
`config/app_config.php` → `auth`:
- **`mode = 'wenalytics'`** (default): the logged-in Wenalytics user is accepted when their `role` is in
  `allowed_roles` (default `superadmin`) or their `user_id` is in `allowed_user_ids`. Users who are not logged in
  are sent to the Wenalytics login; other roles get "Access denied".
  - If Wenalytics uses a custom session save path, set `auth.wenalytics.save_path`.
  - If the module is not served from inside the Wenalytics folder, set `auth.wenalytics.base_url`.
- **`mode = 'local'`**: standalone login with `local_users` (`username => password_hash(...)`).

POST requests need the CSRF token from the page. The module keeps its own session cookie (`PROTECHONBOARD`, limited
to the module path).

## How data flows
1. **Onboarding** (`onboarding/`):
   1. Enter a store code. The module fetches the day's Protech data and lists the distinct sensors as New,
      Onboarded or Inactive, with suggested device and sensor types.
   2. Select sensors and register them. In one transaction this creates the store code, devices (code
      `{TYPE}-{8 digits}`, optional device name), meter details and sensors. A **new** store gets sync and rollup
      switched on; a store code that already existed keeps them off.
   3. Registering again changes nothing.
2. **Sync** (cron or the dashboard Sync button):
   - fetches today for every store with sync enabled, plus yesterday during the first 60 minutes after midnight;
   - logs the call in `newbms_api_pull_batches` and stamps its `BatchID` on the inserted rows;
   - inserts readings of active registered sensors only into `newbms_device_sensor_logs_today`;
   - is idempotent: the unique key (sensor, TxnDate, TxnFrom, TxnTo) means duplicates are counted, not inserted.
3. **Rollup** (cron, nightly after `cron.rollup_time`, default 01:15, or the Rollup button):
   - builds one row per sensor per day in `newbms_device_sensor_logs_daily` (found by sensor + date and updated,
     otherwise inserted):
     - **SUM:** consumption;
     - **LEVEL:** min, max and latest;
     - **STATUS:** ON/OFF/unknown seconds and events;
   - keeps the readings as RawData (the daily reading count is the length of that list);
   - then purges raw rows older than `cron.today_retention_days`, but only for days that were rolled up.
4. **Sensor Monitor** merges the daily RawData with the today log.
   - **Status:** ONLINE (≤120 min since the last reading), OFFLINE (≤24 h), otherwise DISCONNECTED.
   - **Missing data:** the expected interval is the median gap between readings. A gap longer than 1.5× that
     interval counts as missing data.

The **Sync Logs** page shows the runs (`newbms_protech_sync_runs`), cron executions (`newbms_protech_cron_runs`),
Protech calls (`newbms_api_pull_batches`) and errors (`newbms_cronlogs`).

## Dummy devices & virtual sensors
Menu **Dummy Devices** (`dummy/`) creates devices and sensors with no Protech hardware behind them, for testing,
demos and simulation.

- **Where they live:** only in `newbms_protech_dummy_devices`, `…_dummy_sensors`, `…_virtual_mappings` and
  `…_dummy_readings` (migration `0002`).
  - The Protech sync, rollup, API client, reports and configuration export never read these tables, so dummy
    devices are never sent to Protech.
  - The dummy code never writes to the shared `newbms_*` tables. Real readings are only read, as mapping sources.
- **Devices:** fields are store code (an existing Protech store or any code such as `DEMO1`), name, station ID,
  category, device type, description and status.
  - Codes are generated as `DMY-<store>-0001`.
  - Every record has `IsDummy = 1` and is shown with a **DUMMY** badge.
- **Sensors:** fields are name, sensor type, meter number, line number, parameter, default value, unit, min, max
  and status. The quick-add box takes several sensors at once, one per line (`Name, Default, Unit, Min, Max`).
- **Where a sensor's value comes from** (shown everywhere as a source badge):

  | Source | Value |
  |---|---|
  | `DEFAULT` | the configured default value |
  | `MANUAL` | the last value entered under **Manual Reading Update** (the default until one is entered) |
  | `MAPPED` | the reading of a mapped source sensor (see **Mappings** below) |
  | `FALLBACK` | the sensor's fallback value, used when the mapped source is unavailable and the fallback is switched on |
  | `UNAVAILABLE` | the mapped source is unavailable and there is no fallback |

  A mapped source is unavailable when the mapping is disabled, or the source is inactive, missing or older than
  the mapping's stale limit (default 120 min).
  Values outside min … max are flagged in red. Default, fallback and manual values outside the range are refused.
- **Mappings** (Virtual Sensor Mapping):
  - **Source and destination:** the source is another dummy sensor or an existing onboarded sensor; the
    destination is a dummy sensor.
  - **Methods:** *direct* passes the value through; *transformation* computes value × multiplier + offset, with an
    optional clamp to the sensor's min/max.
  - **Controls:** each mapping can be enabled or disabled. A live preview shows the resulting value before saving.
  - **Map a whole device:** pairs sensors with the same name and line, with a preview first.
  - **Cycles:** circular mappings (A → B → A, including longer loops) are refused.
- **Monitoring:**
  - **Dummy Device Monitor:** current value, source and last update, with a history chart per sensor.
  - **Sensor Monitor:** has a *Devices: All / Actual / Dummy* filter. Dummy devices appear under their store code
    with a reading-source column. Reports and Excel exports stay real-data-only.
- **History:**
  - **What is recorded:** every manual update, plus a snapshot of every active dummy sensor each
    `dummy.snapshot_minutes`, taken by `cron/dummy_snapshot_cron.php` or the *Record snapshot now* button.
  - **Retention:** history older than `dummy.retention_days` (default 90) is deleted.
- **Deleting a dummy device:** also removes its sensors, mappings and history. It is refused while a sensor of
  another dummy device still uses one of its sensors as a mapping source.

## Command line
```
php cron/protech_sync_cron.php                       # normal run (respects the interval)
php cron/protech_sync_cron.php --force               # run now
php cron/protech_sync_cron.php --store=0003 --date=2026-12-07   # re-sync one store/date
php cron/protech_sync_cron.php --rollup=2026-12-07 [--store=0003]  # (re)build daily rows for a date
php cron/sync_status.php                             # health JSON; exit 1 when the cron is late/failing
php cron/dummy_snapshot_cron.php [--force] [--quiet] # record dummy / virtual sensor values (separate job)
php database/install.php [--check|--sql] [--prefix=..] [--database=..]
php database/migrate.php [status|check|up|sql] [--allow-shared] [--backup-dir=..|--no-backup] [--dry-run] [--to=N]
php database/config_transfer.php export|import ...
```
- **URL trigger:** set `cron.cron_key`, then call `cron/protech_sync_cron.php?key=...`. Without a key the URL is
  disabled.
- **Read-only device API:** set `device_api_key`, then call `api/device_api.php?action=stores|devices|sensors|readings`
  with the header `X-Api-Key`.

## Folder layout
| Folder | Contents |
|---|---|
| `core/` | bootstrap, table map (`Schema.php`), PDO wrapper with prefix, migration runner (`Migrator.php`), auth/session bridge, layout |
| `models/` | onboarding, categories, device types, devices, sensors, monitor, reports, logs, dummy devices, virtual mappings |
| `libraries/` | Protech API client, row processing + daily aggregation, sync, rollup, xlsx writer, configuration export/import, dummy value resolution |
| `dashboard/`, `onboarding/`, `categories/`, `device_types/`, `sensors/`, `sensor_monitor/`, `reports/` | pages and their JSON endpoints |
| `api/` | manual sync/rollup, raw Protech preview, key-protected device API |
| `cron/` | the cron job, health check and dummy snapshot job |
| `dummy/` | Dummy Device Management (dummy devices, sensors, virtual mappings, manual values, monitor) |
| `database/` | `tables.sql` (baseline) and `seed.sql` templates, `migrations/`, `install.php`, `migrate.php`, `config_transfer.php` |
| `system/` | read-only Database page and configuration download |
| `assets/` | CSS/JS (Bootstrap 5, Chart.js and Bootstrap Icons from CDN) |
