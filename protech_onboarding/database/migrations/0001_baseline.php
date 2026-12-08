<?php
/**
 * Version 1 - baseline. Creates every table of database/tables.sql that does not exist yet and
 * verifies the existing ones (columns and unique keys the module needs). Never alters a table,
 * so it is safe on a fresh database and on an existing NIFT BMS tenant alike.
 */
return [
    'description' => 'Baseline: create missing tables from tables.sql, verify existing ones',
    'scope'       => 'module',
    'up'          => function (Migrator $m) {
        $m->baseline();
    },
];
