<?php
defined('BASEPATH') OR exit('No direct script access allowed');
// Copy to report_db.php (gitignored) and fill in a READ-ONLY (SELECT-only) MySQL user
// on the server that holds the populated protech_bms database.
//   CREATE USER 'report_ro'@'%' IDENTIFIED BY '...';
//   GRANT SELECT ON protech_bms.* TO 'report_ro'@'%';
$db['report'] = array(
	'dsn'	=> '',
	'hostname' => 'PRODUCTION_HOST',
	'username' => 'report_ro',
	'password' => '',
	'database' => 'protech_bms',
	'dbdriver' => 'mysqli',
	'dbprefix' => '',
	'pconnect' => FALSE,
	'db_debug' => FALSE,
	'cache_on' => FALSE,
	'cachedir' => '',
	'char_set' => 'utf8',
	'dbcollat' => 'utf8_general_ci',
	'swap_pre' => '',
	'encrypt' => FALSE,
	'compress' => TRUE,
	'stricton' => FALSE,
	'failover' => array(),
	'save_queries' => FALSE
);
