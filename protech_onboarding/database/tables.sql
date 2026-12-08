-- =====================================================================
-- Protech Device Onboarding - table template (NIFT Mumbai BMS architecture)
--
-- The PREFIX token (in braces) is replaced by config/client.php 'table_prefix' (e.g. nift_ -> nift_newbms_devices).
-- Do not import this file directly: run   php database/install.php
-- (or  php database/install.php --sql > install.sql  to get the rendered SQL).
--
-- Part 1: NIFT BMS tables, column-for-column identical to the NIFT Mumbai tenant
--         ({slug}_newbms_*). CREATE TABLE IF NOT EXISTS only - existing tables are
--         never altered. Like NIFT, no foreign keys: relations are kept by IDs.
-- Part 2: tables used only by this module (newbms_protech_*).
--
-- This file is the FROZEN BASELINE (schema version 1, migration 0001_baseline).
-- Do not edit it for later changes: add a migration in database/migrations/.
-- =====================================================================

-- ------------------------------------------------------------- Part 1

-- {PREFIX}newbms_vendors
CREATE TABLE IF NOT EXISTS `{PREFIX}newbms_vendors` (
  `VendorID` int unsigned NOT NULL AUTO_INCREMENT,
  `VendorCode` varchar(50) NOT NULL,
  `VendorName` varchar(100) NOT NULL,
  `APIBaseURL` varchar(255) DEFAULT NULL,
  `AuthType` varchar(50) DEFAULT NULL,
  `APIAccessToken` text,
  `TokenExpiryDate` datetime DEFAULT NULL,
  `IsActive` tinyint(1) NOT NULL DEFAULT '1',
  `CreatedBy` bigint unsigned DEFAULT '0',
  `CreatedDate` datetime DEFAULT CURRENT_TIMESTAMP,
  `UpdatedBy` bigint unsigned DEFAULT '0',
  `UpdatedDate` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`VendorID`),
  UNIQUE KEY `uk_newbms_vendors_code` (`VendorCode`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- {PREFIX}newbms_vendor_storecodes
CREATE TABLE IF NOT EXISTS `{PREFIX}newbms_vendor_storecodes` (
  `VendorStoreCodeID` int unsigned NOT NULL AUTO_INCREMENT,
  `VendorID` int unsigned NOT NULL,
  `StoreCode` varchar(100) NOT NULL,
  `IsActive` tinyint(1) NOT NULL DEFAULT '1',
  `CreatedBy` bigint unsigned DEFAULT '0',
  `CreatedDate` datetime DEFAULT CURRENT_TIMESTAMP,
  `UpdatedBy` bigint unsigned DEFAULT '0',
  `UpdatedDate` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`VendorStoreCodeID`),
  UNIQUE KEY `uk_newbms_vendor_storecodes` (`VendorID`,`StoreCode`),
  KEY `idx_newbms_vendor_storecodes_vendor` (`VendorID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- {PREFIX}newbms_categories
CREATE TABLE IF NOT EXISTS `{PREFIX}newbms_categories` (
  `CategoryID` int unsigned NOT NULL AUTO_INCREMENT,
  `CategoryCode` varchar(50) NOT NULL,
  `ParentCategoryID` int DEFAULT '0',
  `CategoryName` varchar(255) NOT NULL,
  `CategoryIcon` longblob,
  `Description` text,
  `IsLocationEnabled` tinyint(1) DEFAULT '0',
  `SourceID` int DEFAULT '0',
  `AccessLevelCode` varchar(5) DEFAULT 'S',
  `CreatedBy` bigint unsigned DEFAULT '0',
  `CreatedDate` datetime DEFAULT CURRENT_TIMESTAMP,
  `UpdatedBy` bigint unsigned DEFAULT '0',
  `UpdatedDate` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `DisplayOrder` int DEFAULT '0',
  `IsActive` tinyint unsigned NOT NULL DEFAULT '1',
  PRIMARY KEY (`CategoryID`),
  UNIQUE KEY `uk_newbms_categories_code` (`CategoryCode`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- {PREFIX}newbms_devicetypes
CREATE TABLE IF NOT EXISTS `{PREFIX}newbms_devicetypes` (
  `DeviceTypeID` int unsigned NOT NULL AUTO_INCREMENT,
  `CategoryID` int unsigned NOT NULL,
  `DeviceTypeCode` varchar(20) NOT NULL DEFAULT 'S',
  `DeviceType` varchar(255) NOT NULL,
  `SourceID` int DEFAULT '0',
  `AccessLevelCode` varchar(5) DEFAULT 'S',
  `IsActive` tinyint unsigned NOT NULL DEFAULT '1',
  `DisplayOrder` int unsigned DEFAULT NULL,
  `CreatedBy` bigint unsigned DEFAULT '0',
  `CreatedDate` datetime DEFAULT CURRENT_TIMESTAMP,
  `UpdatedBy` bigint unsigned DEFAULT '0',
  `UpdatedDate` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`DeviceTypeID`),
  UNIQUE KEY `uk_newbms_devicetypes_code` (`DeviceTypeCode`),
  KEY `idx_newbms_devicetypes_category` (`CategoryID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- {PREFIX}newbms_devices
CREATE TABLE IF NOT EXISTS `{PREFIX}newbms_devices` (
  `DeviceID` int unsigned NOT NULL AUTO_INCREMENT,
  `VendorStoreCodeID` int unsigned NOT NULL,
  `DeviceTypeID` int unsigned DEFAULT NULL,
  `DeviceCode` varchar(50) NOT NULL,
  `DeviceName` varchar(255) NOT NULL,
  `DeviceNameBKP` varchar(255) DEFAULT NULL,
  `LocationID` int DEFAULT '0',
  `CustomLocationID` int DEFAULT '0',
  `EquipmentID` int DEFAULT '0',
  `IsOnline` tinyint NOT NULL DEFAULT '1',
  `SourceID` int DEFAULT '0',
  `AccessLevelCode` varchar(5) DEFAULT 'S',
  `IsActive` tinyint unsigned NOT NULL DEFAULT '1',
  `CreatedBy` bigint unsigned DEFAULT '0',
  `CreatedDate` datetime DEFAULT CURRENT_TIMESTAMP,
  `UpdatedBy` bigint unsigned DEFAULT '0',
  `UpdatedDate` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`DeviceID`),
  UNIQUE KEY `uk_newbms_devices_code` (`DeviceCode`),
  KEY `idx_newbms_devices_storecode` (`VendorStoreCodeID`),
  KEY `idx_newbms_devices_type` (`DeviceTypeID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- {PREFIX}newbms_device_meterdetails
CREATE TABLE IF NOT EXISTS `{PREFIX}newbms_device_meterdetails` (
  `DeviceMeterDetailID` int unsigned NOT NULL AUTO_INCREMENT,
  `DeviceID` int unsigned NOT NULL,
  `VendorStoreCodeID` int unsigned NOT NULL,
  `StationId` varchar(50) DEFAULT NULL,
  `StationName` varchar(255) DEFAULT NULL,
  `UtilityName` varchar(100) DEFAULT NULL,
  `UtilityID` int unsigned DEFAULT NULL,
  `UtilityGroup` varchar(45) DEFAULT NULL,
  `LocationName` varchar(100) DEFAULT NULL,
  `LocationGroup` varchar(100) DEFAULT NULL,
  `MeterName` varchar(100) DEFAULT NULL,
  `MeterSerial` varchar(45) DEFAULT NULL,
  `MeterType` varchar(45) DEFAULT NULL,
  `OnboardingLineName` varchar(50) NOT NULL DEFAULT '' COMMENT 'Empty for grouped devices; vendor line for one-device-per-line',
  `TankCapacity` decimal(12,4) DEFAULT '0.0000',
  `TankTypeCode` varchar(5) DEFAULT NULL COMMENT 'RT=Rooftop Tank, US=Underground Sump, OH=Overhead Tank, ER=Elevated Reservoir',
  `TankLength` decimal(10,2) NOT NULL DEFAULT '0.00',
  `TankBreadth` decimal(10,2) NOT NULL DEFAULT '0.00',
  `TankHeight` decimal(10,2) NOT NULL DEFAULT '0.00',
  `DimensionUnit` varchar(10) NOT NULL DEFAULT 'm',
  `IsOverHeadTank` tinyint NOT NULL DEFAULT '1' COMMENT '0=sump, 1=overhead tank,2=rooftank\r\n',
  `IsPlastic` tinyint NOT NULL DEFAULT '1' COMMENT '0=cement, 1=plastic',
  `IsRoundInShape` tinyint NOT NULL DEFAULT '1' COMMENT '0=square, 1= round',
  `IsSolenoid` tinyint NOT NULL DEFAULT '1' COMMENT '0 =Not Solenoid 1=Solenoid ',
  `SolenoidModeCode` varchar(1) DEFAULT NULL COMMENT 'A=Auto, M=Manual',
  `SolenoidOpenPercent` decimal(5,2) NOT NULL DEFAULT '0.00',
  `SolenoidClosePercent` decimal(5,2) NOT NULL DEFAULT '0.00',
  `IsStatusModule` tinyint NOT NULL DEFAULT '1' COMMENT '1=Volume 0=Status',
  `IsActive` tinyint unsigned NOT NULL DEFAULT '1',
  `CreatedBy` bigint unsigned DEFAULT '0',
  `CreatedDate` datetime DEFAULT CURRENT_TIMESTAMP,
  `UpdatedBy` bigint unsigned DEFAULT '0',
  `UpdatedDate` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`DeviceMeterDetailID`),
  UNIQUE KEY `uk_newbms_meterdetails_identity` (`VendorStoreCodeID`,`StationId`,`UtilityID`,`LocationName`,`MeterSerial`,`MeterType`,`OnboardingLineName`),
  KEY `idx_newbms_meterdetails_device` (`DeviceID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- {PREFIX}newbms_device_sensor_types
CREATE TABLE IF NOT EXISTS `{PREFIX}newbms_device_sensor_types` (
  `DeviceSensorTypeID` int unsigned NOT NULL AUTO_INCREMENT,
  `SensorTypeCode` varchar(50) NOT NULL DEFAULT 'S',
  `SensorType` varchar(255) NOT NULL,
  `IsCumulative` tinyint(1) NOT NULL DEFAULT '0',
  `SourceID` int DEFAULT '0',
  `AccessLevelCode` varchar(5) DEFAULT 'S',
  `IsActive` tinyint unsigned NOT NULL DEFAULT '1',
  `CreatedBy` bigint unsigned DEFAULT '0',
  `CreatedDate` datetime DEFAULT CURRENT_TIMESTAMP,
  `UpdatedBy` bigint unsigned DEFAULT '0',
  `UpdatedDate` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `AggregationMode` varchar(16) NOT NULL DEFAULT 'SUM',
  PRIMARY KEY (`DeviceSensorTypeID`),
  UNIQUE KEY `uk_newbms_sensor_types_code` (`SensorTypeCode`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- {PREFIX}newbms_device_sensors
CREATE TABLE IF NOT EXISTS `{PREFIX}newbms_device_sensors` (
  `DeviceProtechSensorID` int unsigned NOT NULL AUTO_INCREMENT,
  `DeviceID` int unsigned NOT NULL,
  `DeviceMeterDetailID` int unsigned NOT NULL,
  `DeviceSensorTypeID` int unsigned DEFAULT NULL,
  `SensorName` varchar(255) NOT NULL COMMENT 'LineConnected column in vendor data',
  `LineName` varchar(50) NOT NULL,
  `SensorModel` varchar(100) DEFAULT NULL,
  `LastTxnDate` datetime DEFAULT NULL,
  `ExcludeFromDaily` tinyint(1) NOT NULL DEFAULT '0',
  `MinThresholdValue` decimal(12,4) NOT NULL DEFAULT '0.0000',
  `MaxThresholdValue` decimal(12,4) NOT NULL DEFAULT '0.0000',
  `FloatPositionPercent` decimal(5,2) DEFAULT NULL,
  `UomName` varchar(45) DEFAULT NULL,
  `UomScale` varchar(45) DEFAULT NULL,
  `UomGraph` varchar(45) DEFAULT NULL,
  `Multiplier` decimal(12,4) DEFAULT '1.0000',
  `IsActive` tinyint(1) DEFAULT '1',
  `CreatedBy` int unsigned NOT NULL DEFAULT '0',
  `CreatedDate` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `UpdatedBy` int unsigned DEFAULT NULL,
  `UpdatedDate` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`DeviceProtechSensorID`),
  UNIQUE KEY `uk_newbms_sensors_identity` (`DeviceMeterDetailID`,`SensorName`,`LineName`),
  KEY `idx_newbms_sensors_device` (`DeviceID`),
  KEY `idx_newbms_sensors_type` (`DeviceSensorTypeID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- {PREFIX}newbms_device_sensor_logs_today
CREATE TABLE IF NOT EXISTS `{PREFIX}newbms_device_sensor_logs_today` (
  `DeviceProtechSensorLogID` bigint unsigned NOT NULL AUTO_INCREMENT,
  `BatchID` bigint unsigned DEFAULT NULL,
  `RawPayloadID` bigint unsigned DEFAULT NULL,
  `DeviceProtechSensorID` int unsigned NOT NULL,
  `TxnDate` datetime NOT NULL,
  `TxnFrom` datetime NOT NULL,
  `TxnTo` datetime NOT NULL,
  `PrvReading` decimal(12,4) DEFAULT '0.0000',
  `CurReading` decimal(12,4) DEFAULT '0.0000',
  `Consumption` decimal(12,4) DEFAULT '0.0000',
  `CreatedDate` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`DeviceProtechSensorLogID`),
  UNIQUE KEY `uk_newbms_logs_today_unique` (`DeviceProtechSensorID`,`TxnDate`,`TxnFrom`,`TxnTo`),
  KEY `idx_newbms_logs_today_sensor` (`DeviceProtechSensorID`,`TxnDate`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- {PREFIX}newbms_device_sensor_logs_daily
CREATE TABLE IF NOT EXISTS `{PREFIX}newbms_device_sensor_logs_daily` (
  `DeviceSensorDailyLogID` bigint unsigned NOT NULL AUTO_INCREMENT,
  `DeviceProtechSensorID` int unsigned NOT NULL,
  `SummaryDate` date NOT NULL,
  `TxnFrom` datetime NOT NULL,
  `TxnTo` datetime NOT NULL,
  `Consumption` decimal(12,4) DEFAULT '0.0000',
  `RawData` longtext,
  `CreatedDate` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `AggregationMode` varchar(16) NOT NULL DEFAULT 'SUM',
  `MinValue` decimal(18,4) DEFAULT NULL,
  `MaxValue` decimal(18,4) DEFAULT NULL,
  `LatestValue` decimal(18,4) DEFAULT NULL,
  `State1Seconds` int unsigned DEFAULT NULL,
  `State0Seconds` int unsigned DEFAULT NULL,
  `EventCount` int unsigned DEFAULT NULL,
  `UnknownSeconds` int unsigned DEFAULT NULL,
  PRIMARY KEY (`DeviceSensorDailyLogID`),
  UNIQUE KEY `uk_newbms_logs_hourly_unique` (`DeviceProtechSensorID`,`TxnFrom`,`TxnTo`),
  KEY `idx_newbms_logs_hourly_sensor` (`DeviceProtechSensorID`,`SummaryDate`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- {PREFIX}newbms_cronlogs
CREATE TABLE IF NOT EXISTS `{PREFIX}newbms_cronlogs` (
  `CronLogID` bigint unsigned NOT NULL AUTO_INCREMENT,
  `ErrorMessage` text,
  `TaskName` varchar(255) DEFAULT NULL,
  `LoggedTime` datetime DEFAULT NULL,
  PRIMARY KEY (`CronLogID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- {PREFIX}newbms_api_pull_batches
CREATE TABLE IF NOT EXISTS `{PREFIX}newbms_api_pull_batches` (
  `BatchID` bigint unsigned NOT NULL AUTO_INCREMENT,
  `VendorStoreCodeID` int unsigned NOT NULL,
  `QueryDate` date DEFAULT NULL,
  `RequestPayload` longtext,
  `ResponseStatus` varchar(50) DEFAULT NULL,
  `HTTPStatusCode` int DEFAULT NULL,
  `RecordsReceived` int NOT NULL DEFAULT '0',
  `StartedDate` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `CompletedDate` datetime DEFAULT NULL,
  `ErrorMessage` text,
  `CreatedDate` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`BatchID`),
  KEY `idx_newbms_batches_storecode` (`VendorStoreCodeID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- {PREFIX}newbms_api_raw_payloads
CREATE TABLE IF NOT EXISTS `{PREFIX}newbms_api_raw_payloads` (
  `RawPayloadID` bigint unsigned NOT NULL AUTO_INCREMENT,
  `BatchID` bigint unsigned NOT NULL,
  `VendorStoreCodeID` int unsigned NOT NULL,
  `StoreCode` varchar(100) DEFAULT NULL,
  `PayloadJSON` longtext NOT NULL,
  `CreatedDate` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`RawPayloadID`),
  KEY `idx_newbms_raw_payloads_batch` (`BatchID`),
  KEY `idx_newbms_raw_payloads_storecode` (`VendorStoreCodeID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- ------------------------------------------------------------- Part 2

-- {PREFIX}newbms_protech_stores: store codes managed by this module
CREATE TABLE IF NOT EXISTS `{PREFIX}newbms_protech_stores` (
  `ProtechStoreID` int unsigned NOT NULL AUTO_INCREMENT,
  `VendorStoreCodeID` int unsigned NOT NULL COMMENT 'newbms_vendor_storecodes.VendorStoreCodeID',
  `StoreName` varchar(150) DEFAULT NULL,
  `SyncEnabled` tinyint(1) NOT NULL DEFAULT '0' COMMENT '1 = this module syncs readings for the store',
  `RollupEnabled` tinyint(1) NOT NULL DEFAULT '0' COMMENT '1 = this module builds daily summaries for the store',
  `LastSyncAt` datetime DEFAULT NULL,
  `LastSyncStatus` varchar(20) DEFAULT NULL,
  `CreatedBy` bigint unsigned DEFAULT '0',
  `CreatedDate` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `UpdatedDate` datetime DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`ProtechStoreID`),
  UNIQUE KEY `uk_protech_stores_storecode` (`VendorStoreCodeID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='Store codes managed by the Protech onboarding module';

-- {PREFIX}newbms_protech_sync_runs: sync / rollup / purge history with counts
CREATE TABLE IF NOT EXISTS `{PREFIX}newbms_protech_sync_runs` (
  `RunID` bigint unsigned NOT NULL AUTO_INCREMENT,
  `CronRunID` bigint unsigned DEFAULT NULL COMMENT 'newbms_protech_cron_runs.CronRunID when started by the cron',
  `BatchID` bigint unsigned DEFAULT NULL COMMENT 'newbms_api_pull_batches.BatchID of the Protech call (SYNC)',
  `RunType` varchar(10) NOT NULL COMMENT 'SYNC / ROLLUP / PURGE',
  `StoreCode` varchar(100) DEFAULT NULL,
  `QueryDate` date DEFAULT NULL,
  `TriggeredBy` varchar(100) NOT NULL DEFAULT 'CRON',
  `StartedAt` datetime NOT NULL,
  `FinishedAt` datetime DEFAULT NULL,
  `Fetched` int unsigned NOT NULL DEFAULT '0',
  `Matched` int unsigned NOT NULL DEFAULT '0',
  `Inserted` int unsigned NOT NULL DEFAULT '0',
  `Duplicate` int unsigned NOT NULL DEFAULT '0',
  `Unregistered` int unsigned NOT NULL DEFAULT '0',
  `Invalid` int unsigned NOT NULL DEFAULT '0',
  `Failed` int unsigned NOT NULL DEFAULT '0',
  `Status` varchar(20) NOT NULL DEFAULT 'RUNNING' COMMENT 'RUNNING / SUCCESS / PARTIAL / FAILED / SKIPPED',
  `ErrorMessage` text,
  PRIMARY KEY (`RunID`),
  KEY `idx_protech_sync_runs_store` (`StoreCode`,`StartedAt`),
  KEY `idx_protech_sync_runs_started` (`StartedAt`),
  KEY `idx_protech_sync_runs_cron` (`CronRunID`),
  KEY `idx_protech_sync_runs_type_date` (`RunType`,`QueryDate`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='Sync / rollup / purge runs of the Protech onboarding module';

-- {PREFIX}newbms_protech_cron_runs: one row per cron execution
CREATE TABLE IF NOT EXISTS `{PREFIX}newbms_protech_cron_runs` (
  `CronRunID` bigint unsigned NOT NULL AUTO_INCREMENT,
  `JobName` varchar(50) NOT NULL DEFAULT 'protech_sync',
  `Host` varchar(100) DEFAULT NULL,
  `PID` int unsigned DEFAULT NULL,
  `StartedAt` datetime NOT NULL,
  `FinishedAt` datetime DEFAULT NULL,
  `Status` varchar(20) NOT NULL DEFAULT 'RUNNING' COMMENT 'RUNNING / SUCCESS / PARTIAL / FAILED',
  `StoresProcessed` int unsigned NOT NULL DEFAULT '0',
  `Inserted` int unsigned NOT NULL DEFAULT '0',
  `Message` text,
  PRIMARY KEY (`CronRunID`),
  KEY `idx_protech_cron_runs_job` (`JobName`,`StartedAt`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='Cron executions of the Protech onboarding module';

-- {PREFIX}newbms_protech_migrations: schema version history (see database/migrate.php)
CREATE TABLE IF NOT EXISTS `{PREFIX}newbms_protech_migrations` (
  `MigrationID` int unsigned NOT NULL AUTO_INCREMENT,
  `Version` int unsigned NOT NULL COMMENT 'Number of database/migrations/NNNN_*.php|sql',
  `Name` varchar(150) NOT NULL,
  `Scope` varchar(10) NOT NULL DEFAULT 'module' COMMENT 'module / shared',
  `Checksum` char(40) NOT NULL COMMENT 'sha1 of the migration file (LF line endings)',
  `Status` varchar(10) NOT NULL COMMENT 'SUCCESS / FAILED / SKIPPED',
  `AppliedAt` datetime NOT NULL,
  `AppliedBy` varchar(150) DEFAULT NULL,
  `DurationMs` int unsigned NOT NULL DEFAULT '0',
  `ErrorMessage` text,
  PRIMARY KEY (`MigrationID`),
  UNIQUE KEY `uk_protech_migrations_version` (`Version`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='Schema migrations applied by the Protech onboarding module';
