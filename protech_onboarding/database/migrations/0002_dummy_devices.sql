-- @scope: module
-- @description: Dummy devices, dummy sensors, virtual sensor mappings and dummy reading history
--
-- Simulation data only. These tables are never read by the Protech sync / rollup / API code,
-- and the dummy code never writes to the shared NIFT newbms_* tables.

CREATE TABLE IF NOT EXISTS {dummy_devices} (
  `DummyDeviceID` int unsigned NOT NULL AUTO_INCREMENT,
  `DeviceCode` varchar(60) NOT NULL COMMENT 'Auto: DMY-<store>-0001',
  `StoreCode` varchar(100) NOT NULL,
  `DeviceName` varchar(255) NOT NULL,
  `StationId` varchar(50) DEFAULT NULL,
  `CategoryID` int unsigned DEFAULT NULL COMMENT 'newbms_categories.CategoryID (read only)',
  `DeviceTypeID` int unsigned DEFAULT NULL COMMENT 'newbms_devicetypes.DeviceTypeID (read only)',
  `Description` text,
  `Status` varchar(10) NOT NULL DEFAULT 'ACTIVE' COMMENT 'ACTIVE / INACTIVE',
  `IsDummy` tinyint(1) NOT NULL DEFAULT '1' COMMENT 'Always 1: simulated device, not Protech hardware',
  `CreatedBy` varchar(100) DEFAULT NULL,
  `CreatedDate` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `UpdatedBy` varchar(100) DEFAULT NULL,
  `UpdatedDate` datetime DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`DummyDeviceID`),
  UNIQUE KEY `uk_protech_dummy_devices_code` (`DeviceCode`),
  KEY `idx_protech_dummy_devices_store` (`StoreCode`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='Dummy (simulated) devices';

CREATE TABLE IF NOT EXISTS {dummy_sensors} (
  `DummySensorID` int unsigned NOT NULL AUTO_INCREMENT,
  `DummyDeviceID` int unsigned NOT NULL,
  `SensorName` varchar(255) NOT NULL,
  `DeviceSensorTypeID` int unsigned DEFAULT NULL COMMENT 'newbms_device_sensor_types (read only)',
  `MeterNumber` varchar(50) NOT NULL DEFAULT '',
  `LineNumber` varchar(50) NOT NULL DEFAULT '',
  `ParameterName` varchar(100) DEFAULT NULL,
  `Unit` varchar(45) DEFAULT NULL,
  `MinimumValue` decimal(18,4) DEFAULT NULL,
  `MaximumValue` decimal(18,4) DEFAULT NULL,
  `DefaultValue` decimal(18,4) NOT NULL DEFAULT '0.0000',
  `ValueMode` varchar(10) NOT NULL DEFAULT 'DEFAULT' COMMENT 'DEFAULT / MANUAL / MAPPED',
  `ManualValue` decimal(18,4) DEFAULT NULL,
  `ManualUpdatedAt` datetime DEFAULT NULL,
  `ManualUpdatedBy` varchar(100) DEFAULT NULL,
  `FallbackEnabled` tinyint(1) NOT NULL DEFAULT '0',
  `FallbackValue` decimal(18,4) DEFAULT NULL,
  `Status` varchar(10) NOT NULL DEFAULT 'ACTIVE' COMMENT 'ACTIVE / INACTIVE',
  `CreatedBy` varchar(100) DEFAULT NULL,
  `CreatedDate` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `UpdatedBy` varchar(100) DEFAULT NULL,
  `UpdatedDate` datetime DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`DummySensorID`),
  UNIQUE KEY `uk_protech_dummy_sensors_identity` (`DummyDeviceID`,`MeterNumber`,`LineNumber`,`SensorName`),
  KEY `idx_protech_dummy_sensors_device` (`DummyDeviceID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='Dummy (simulated) sensors';

CREATE TABLE IF NOT EXISTS {virtual_mappings} (
  `MappingID` int unsigned NOT NULL AUTO_INCREMENT,
  `TargetSensorID` int unsigned NOT NULL COMMENT 'Destination: newbms_protech_dummy_sensors.DummySensorID',
  `SourceKind` varchar(10) NOT NULL COMMENT 'DUMMY / ACTUAL',
  `SourceSensorID` int unsigned NOT NULL COMMENT 'DummySensorID or newbms_device_sensors.DeviceProtechSensorID',
  `Method` varchar(10) NOT NULL DEFAULT 'DIRECT' COMMENT 'DIRECT / TRANSFORM',
  `Multiplier` decimal(18,6) NOT NULL DEFAULT '1.000000',
  `ValueOffset` decimal(18,4) NOT NULL DEFAULT '0.0000',
  `ClampToRange` tinyint(1) NOT NULL DEFAULT '0',
  `StaleMinutes` int unsigned NOT NULL DEFAULT '120' COMMENT 'Source unavailable when its last reading is older',
  `IsEnabled` tinyint(1) NOT NULL DEFAULT '1',
  `CreatedBy` varchar(100) DEFAULT NULL,
  `CreatedDate` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `UpdatedBy` varchar(100) DEFAULT NULL,
  `UpdatedDate` datetime DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`MappingID`),
  UNIQUE KEY `uk_protech_virtual_mappings_target` (`TargetSensorID`),
  KEY `idx_protech_virtual_mappings_source` (`SourceKind`,`SourceSensorID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='Virtual sensor mappings (source sensor -> dummy sensor)';

CREATE TABLE IF NOT EXISTS {dummy_readings} (
  `ReadingID` bigint unsigned NOT NULL AUTO_INCREMENT,
  `DummySensorID` int unsigned NOT NULL,
  `ReadingAt` datetime NOT NULL,
  `Value` decimal(18,4) DEFAULT NULL,
  `Source` varchar(12) NOT NULL COMMENT 'DEFAULT / MANUAL / MAPPED / FALLBACK / UNAVAILABLE',
  `SourceRef` varchar(255) DEFAULT NULL,
  `Note` varchar(255) DEFAULT NULL,
  `CreatedBy` varchar(100) DEFAULT NULL,
  `CreatedDate` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`ReadingID`),
  UNIQUE KEY `uk_protech_dummy_readings_sensor_time` (`DummySensorID`,`ReadingAt`),
  KEY `idx_protech_dummy_readings_time` (`ReadingAt`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='History of dummy / virtual sensor values';
