-- =====================================================================
-- Protech Device Onboarding - default reference data (template, {PREFIX} = table prefix)
--
-- php database/install.php runs each "-- @seed <table>" block ONLY when that table is
-- still empty, so an existing client's (e.g. NIFT's) reference data is never touched.
-- Codes follow NIFT Mumbai (device types WS/WL/SV/MC, sensor types fs/vs/water_level/...).
-- =====================================================================

-- @seed vendors
INSERT INTO `{PREFIX}newbms_vendors` (`VendorCode`, `VendorName`, `APIBaseURL`, `AuthType`) VALUES
  ('PROTECH', 'Protech', 'https://protechservice.in/ClientDataService/', 'OAUTH_PASSWORD');

-- @seed categories
INSERT INTO `{PREFIX}newbms_categories` (`CategoryCode`, `CategoryName`, `Description`, `DisplayOrder`) VALUES
  ('ENERGY',   'Energy',   'Energy meters and generators', 1),
  ('WATER',    'Water',    'Water meters, tanks, pumps and valves', 2),
  ('CONTROLS', 'Controls', 'Switch controls, run-hours and equipment status', 3);

-- @seed device_types
INSERT INTO `{PREFIX}newbms_devicetypes` (`CategoryID`, `DeviceTypeCode`, `DeviceType`, `DisplayOrder`)
SELECT c.`CategoryID`, d.`code`, d.`name`, d.`ord`
  FROM (
        SELECT 'ENERGY' AS cat, 'EM'  AS code, 'Energy Meter'           AS name, 1 AS ord
  UNION ALL SELECT 'ENERGY',   'DG',  'Diesel Generator',       2
  UNION ALL SELECT 'WATER',    'WS',  'Water Status',           1
  UNION ALL SELECT 'WATER',    'WL',  'Water Level',            2
  UNION ALL SELECT 'WATER',    'SV',  'Solenoid Valve',         3
  UNION ALL SELECT 'WATER',    'MC',  'Motor Control',          4
  UNION ALL SELECT 'WATER',    'WM',  'Water Meter',            5
  UNION ALL SELECT 'WATER',    'FP',  'Fire Pump',              6
  UNION ALL SELECT 'WATER',    'HPS', 'Hydro Pneumatic System', 7
  UNION ALL SELECT 'CONTROLS', 'SW',  'Switch Control',         1
  ) d
  JOIN `{PREFIX}newbms_categories` c ON c.`CategoryCode` = d.`cat`;

-- @seed sensor_types
INSERT INTO `{PREFIX}newbms_device_sensor_types` (`SensorTypeCode`, `SensorType`, `IsCumulative`, `AggregationMode`) VALUES
  ('kwh',               'Energy (kWh)',         1, 'SUM'),
  ('run_hours',         'Run Hours',            1, 'SUM'),
  ('water_flow',        'Water Flow',           1, 'SUM'),
  ('fuel_consumed',     'Fuel Consumed',        0, 'SUM'),
  ('footfall',          'Footfall Count',       0, 'SUM'),
  ('kw',                'Power (kW)',           0, 'LEVEL'),
  ('voltage',           'Voltage',              0, 'LEVEL'),
  ('current',           'Current',              0, 'LEVEL'),
  ('pf',                'Power Factor',         0, 'LEVEL'),
  ('water_level',       'Water Level',          0, 'LEVEL'),
  ('water_depth',       'Water Depth',          0, 'LEVEL'),
  ('pressure',          'Pressure',             0, 'LEVEL'),
  ('temperature',       'Temperature',          0, 'LEVEL'),
  ('humidity',          'Humidity',             0, 'LEVEL'),
  ('fuel_level',        'Fuel Level',           0, 'LEVEL'),
  ('fs',                'Float Sensor',         0, 'STATUS'),
  ('vs',                'Valve Sensor',         0, 'STATUS'),
  ('motor_status',      'Motor Status',         0, 'STATUS'),
  ('motor_trip_status', 'Motor Trip Status',    0, 'STATUS'),
  ('unit_status',       'Unit Status (On/Off)', 0, 'STATUS');
