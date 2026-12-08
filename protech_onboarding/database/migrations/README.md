# Writing a migration

Every change to the database structure is a new file here. Never edit `database/tables.sql` (the frozen
version-1 baseline) or a migration that was already applied anywhere: add the next number instead.

## Naming
`NNNN_short_description.php` (preferred) or `.sql`. Four digits, next free number, lower-case words with `_`.
The number is the schema version.

## Scope
- **`module`**: creates new tables or changes this module's own tables (`newbms_protech_*`).
- **`shared`**: adds columns/indexes to the NIFT BMS tables (`newbms_devices`, `newbms_device_sensors`, …).
  Only additive changes are possible, and they are applied only when the operator runs `up --allow-shared`;
  without it the migration is recorded as SKIPPED and reported on every run.

## PHP template (recommended: idempotent helpers)
```php
<?php
return [
    'description' => 'Add Remarks to devices',
    'scope'       => 'shared',
    'up'          => function (Migrator $m) {
        $m->addColumn('devices', 'Remarks', 'VARCHAR(255) NULL DEFAULT NULL AFTER `DeviceName`');
        $m->addIndex('devices', 'idx_newbms_devices_remarks', ['Remarks']);
    },
];
```

Helpers (table names are logical names from `core/Schema.php`; the client prefix is added automatically):

| Helper | Notes |
|---|---|
| `createTable('name', 'CREATE TABLE {name} (...)')` | add `'name' => 'newbms_protech_...'` to `Schema::TABLES` (and `MODULE_TABLES`) first; no-op when it exists |
| `addColumn($table, $column, $definition)` | no-op when present; NOT NULL needs a DEFAULT on tables with rows |
| `addIndex($table, $name, [$cols], $unique)` | no-op when present; UNIQUE is refused while duplicates exist |
| `modifyColumn($table, $column, $definition)` | module tables only; widening only (bigger int, longer varchar, wider decimal) |
| `exec($sql)` | any statement with `{name}` placeholders; DROP/TRUNCATE/RENAME are refused, shared tables only `ALTER TABLE {t} ADD ...` |
| `hasTable()`, `hasColumn()`, `hasIndex()`, `columns()`, `indexes()` | for your own conditions |

MySQL commits DDL immediately, so keep each step re-runnable (the helpers are): if a migration fails halfway it is
recorded as FAILED and simply runs again on the next `up`.

## SQL template
```sql
-- @scope: module
-- @description: Add Note to protech stores
ALTER TABLE {protech_stores} ADD COLUMN `Note` VARCHAR(100) NULL DEFAULT NULL;
```
Statements end with `;` at the end of a line. Plain SQL is not idempotent - prefer PHP for anything that may be re-run.

## Not possible on purpose
Dropping or renaming tables/columns, narrowing types and deleting data. If such a change is really needed, it is a
manual, documented step on each server (after a backup), followed by a migration that only records the new state.
Data (categories, device types, sensor configuration) is not moved with migrations - use `database/config_transfer.php`.
