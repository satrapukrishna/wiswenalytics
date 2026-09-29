<?php

/*
|--------------------------------------------------------------------------
| DG NOTIFICATION CRON - NEWBMS
|--------------------------------------------------------------------------
|
| Alerts:
| 1. DG ON
| 2. DG OFF
| 3. Fuel Added
| 4. Fuel Removed
| 5. Low Voltage
|
| Push Notification:
| Firebase FCM HTTP v1
|
|--------------------------------------------------------------------------
*/


/*
|--------------------------------------------------------------------------
| REQUIRE FILES
|--------------------------------------------------------------------------
*/

require 'vendor/autoload.php';
require 'util.php';
require 'constants.php';
require 'dbconnect.php';


/*
|--------------------------------------------------------------------------
| PHPMailer
|--------------------------------------------------------------------------
*/

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;
use PHPMailer\PHPMailer\Exception;

require_once __DIR__ . '/vendor/phpmailer/src/Exception.php';
require_once __DIR__ . '/vendor/phpmailer/src/PHPMailer.php';
require_once __DIR__ . '/vendor/phpmailer/src/SMTP.php';


/*
|--------------------------------------------------------------------------
| ERROR REPORTING
|--------------------------------------------------------------------------
*/

ini_set('display_errors', 'ON');
ini_set('display_startup_errors', 1);

error_reporting(E_ALL);


/*
|--------------------------------------------------------------------------
| TIMEZONE
|--------------------------------------------------------------------------
*/

date_default_timezone_set("Asia/Kolkata");


/*
|--------------------------------------------------------------------------
| DATABASE
|--------------------------------------------------------------------------
*/

$db = new DbConnect();


/*
|--------------------------------------------------------------------------
| PREFIX
|--------------------------------------------------------------------------
*/

$prefix = 'tjz4quZA_';


/*
|--------------------------------------------------------------------------
| TABLE NAMES
|--------------------------------------------------------------------------
*/

$TableDevices =
    $prefix . 'newbms_devices';

$TableDeviceTypes =
    $prefix . 'newbms_devicetypes';

$TableMeterDetails =
    $prefix . 'newbms_device_meterdetails';

$TableSensors =
    $prefix . 'newbms_device_sensors';

$TableLogsToday =
    $prefix . 'newbms_device_sensor_logs_today';

$TableNotifications =
    $prefix . 'newbms_notifications';

$TableCronLogs =
    $prefix . 'newbms_cronlogs';


/*
|--------------------------------------------------------------------------
| CONFIGURATION
|--------------------------------------------------------------------------
*/

$DGDeviceTypeID = 2;

$FuelChangeThreshold = 3.00;

$LowVoltageThreshold = 35.00;


/*
|--------------------------------------------------------------------------
| FIREBASE CONFIGURATION
|--------------------------------------------------------------------------
|
| Put your Firebase service account JSON file here.
|
*/

$FirebaseProjectID = 'YOUR_FIREBASE_PROJECT_ID';

$FirebaseServiceAccount =
    __DIR__ . '/firebase-service-account.json';


/*
|--------------------------------------------------------------------------
| CURRENT DATE/TIME
|--------------------------------------------------------------------------
*/

$CurrentDateTime =
    date('Y-m-d H:i:s');


/*
|--------------------------------------------------------------------------
| MAIN PROCESS
|--------------------------------------------------------------------------
*/

try {

    echo PHP_EOL;
    echo "==================================================" . PHP_EOL;
    echo "NewBMS DG Notification Cron" . PHP_EOL;
    echo "==================================================" . PHP_EOL;

    echo "Prefix       : " . $prefix . PHP_EOL;
    echo "Current Time : " . $CurrentDateTime . PHP_EOL;


    /*
    |--------------------------------------------------------------------------
    | GET ACTIVE DG DEVICES
    |--------------------------------------------------------------------------
    */

    $DGDevices =
        $db->ExecuteQueryAndGetArray(
            "
            SELECT
                d.DeviceID,
                d.VendorStoreCodeID,
                d.DeviceTypeID,
                d.DeviceCode,
                d.DeviceName,
                d.LocationID,
                d.CustomLocationID,
                d.EquipmentID,
                d.IsOnline,
                d.SourceID,
                d.AccessLevelCode,
                d.IsActive,
                d.FCMToken
            FROM `" . $TableDevices . "` d
            WHERE d.DeviceTypeID = :DeviceTypeID
              AND d.IsActive = 1
            ORDER BY d.DeviceID ASC
            ",
            [
                ':DeviceTypeID' =>
                    $DGDeviceTypeID
            ]
        );


    /*
    |--------------------------------------------------------------------------
    | NO DEVICES
    |--------------------------------------------------------------------------
    */

    if (empty($DGDevices)) {

        echo "No active DG devices found." . PHP_EOL;

        exit;
    }


    echo "DG Devices   : " .
        count($DGDevices) .
        PHP_EOL;


    $TotalNotifications = 0;


    /*
    |--------------------------------------------------------------------------
    | PROCESS EACH DG
    |--------------------------------------------------------------------------
    */

    foreach ($DGDevices as $Device) {

        $DeviceID =
            (int)$Device['DeviceID'];


        echo PHP_EOL;
        echo "--------------------------------------------------" . PHP_EOL;

        echo "Device ID    : " .
            $DeviceID .
            PHP_EOL;

        echo "Device Code  : " .
            $Device['DeviceCode'] .
            PHP_EOL;

        echo "Device Name  : " .
            $Device['DeviceName'] .
            PHP_EOL;

        echo "--------------------------------------------------" . PHP_EOL;


        /*
        |--------------------------------------------------------------------------
        | GET METER DETAILS
        |--------------------------------------------------------------------------
        */

        $Meters =
            $db->ExecuteQueryAndGetArray(
                "
                SELECT
                    DeviceMeterDetailID,
                    UtilityName,
                    LocationGroup,
                    TankCapacity
                FROM `" . $TableMeterDetails . "`
                WHERE DeviceID = :DeviceID
                  AND IsActive = 1
                ORDER BY DeviceMeterDetailID ASC
                ",
                [
                    ':DeviceID' =>
                        $DeviceID
                ]
            );


        if (empty($Meters)) {

            echo "No active meter found." . PHP_EOL;

            continue;
        }


        /*
        |--------------------------------------------------------------------------
        | PROCESS EACH METER
        |--------------------------------------------------------------------------
        */

        foreach ($Meters as $Meter) {

            $DeviceMeterDetailID =
                (int)$Meter['DeviceMeterDetailID'];


            echo PHP_EOL;
            echo "Meter ID     : " .
                $DeviceMeterDetailID .
                PHP_EOL;


            /*
            |--------------------------------------------------------------------------
            | GET ACTIVE SENSOR NAMES
            |--------------------------------------------------------------------------
            */

            $Sensors =
                $db->ExecuteQueryAndGetArray(
                    "
                    SELECT
                        SensorName
                    FROM `" . $TableSensors . "`
                    WHERE DeviceID = :DeviceID
                      AND DeviceMeterDetailID =
                          :DeviceMeterDetailID
                      AND IsActive = 1
                    ORDER BY SensorName ASC
                    ",
                    [
                        ':DeviceID' =>
                            $DeviceID,

                        ':DeviceMeterDetailID' =>
                            $DeviceMeterDetailID
                    ]
                );


            if (empty($Sensors)) {

                echo "No active sensors found." . PHP_EOL;

                continue;
            }


            /*
            |--------------------------------------------------------------------------
            | SENSOR MAP
            |--------------------------------------------------------------------------
            */

            $SensorMap = [];


            foreach ($Sensors as $Sensor) {

                $SensorName =
                    trim($Sensor['SensorName']);


                if ($SensorName !== '') {

                    $SensorMap[$SensorName] = true;
                }
            }


            echo "Sensors:" . PHP_EOL;


            foreach ($SensorMap as $SensorName => $Exists) {

                echo "  " .
                    $SensorName .
                    PHP_EOL;
            }


            /*
            |--------------------------------------------------------------------------
            | DG ON / OFF
            |--------------------------------------------------------------------------
            */

            if (
                isset($SensorMap['Unit Status'])
            ) {

                $Count =
                    ProcessDGStatusAlert(
                        $db,
                        $TableSensors,
                        $TableLogsToday,
                        $TableNotifications,
                        $Device,
                        $DeviceMeterDetailID,
                        $CurrentDateTime
                    );


                $TotalNotifications +=
                    $Count;
            }


            /*
            |--------------------------------------------------------------------------
            | FUEL ADDED / REMOVED
            |--------------------------------------------------------------------------
            */

            if (
                isset($SensorMap['Fuel Level'])
            ) {

                $Count =
                    ProcessDGFuelAlert(
                        $db,
                        $TableSensors,
                        $TableLogsToday,
                        $TableNotifications,
                        $Device,
                        $DeviceMeterDetailID,
                        $FuelChangeThreshold,
                        $CurrentDateTime
                    );


                $TotalNotifications +=
                    $Count;
            }


            /*
            |--------------------------------------------------------------------------
            | LOW VOLTAGE
            |--------------------------------------------------------------------------
            |
            | IMPORTANT:
            | Latest Battery reading is checked.
            | No 5-minute filter.
            |
            */

            if (
                isset($SensorMap['Battery'])
            ) {

                $Count =
                    ProcessDGLowVoltageAlert(
                        $db,
                        $TableSensors,
                        $TableLogsToday,
                        $TableNotifications,
                        $Device,
                        $DeviceMeterDetailID,
                        $LowVoltageThreshold,
                        $CurrentDateTime
                    );


                $TotalNotifications +=
                    $Count;
            }
        }
    }


    /*
    |--------------------------------------------------------------------------
    | COMPLETED
    |--------------------------------------------------------------------------
    */

    echo PHP_EOL;

    echo "==================================================" .
        PHP_EOL;

    echo "DG Notification Cron Completed" .
        PHP_EOL;

    echo "Total Notifications : " .
        $TotalNotifications .
        PHP_EOL;

    echo "Completed Time      : " .
        date('Y-m-d H:i:s') .
        PHP_EOL;

    echo "==================================================" .
        PHP_EOL;


} catch (Throwable $Exception) {

    echo PHP_EOL;

    echo "DG Notification Error:" .
        PHP_EOL;

    echo $Exception->getMessage() .
        PHP_EOL;


    /*
    |--------------------------------------------------------------------------
    | CRON LOG
    |--------------------------------------------------------------------------
    */

    try {

        $db->ExecuteQuery(
            "
            INSERT INTO `" .
            $TableCronLogs .
            "`
            (
                ErrorMessage,
                TaskName,
                LoggedTime
            )
            VALUES
            (
                :ErrorMessage,
                :TaskName,
                :LoggedTime
            )
            ",
            [
                ':ErrorMessage' =>
                    $Exception->getMessage(),

                ':TaskName' =>
                    'DGNotification',

                ':LoggedTime' =>
                    date('Y-m-d H:i:s')
            ]
        );

    } catch (Throwable $LogException) {

        echo
            "Unable to write cron log: " .
            $LogException->getMessage() .
            PHP_EOL;
    }
}


/*
|--------------------------------------------------------------------------
| FUNCTION
| DG ON / OFF
|--------------------------------------------------------------------------
*/

function ProcessDGStatusAlert(
    $db,
    $TableSensors,
    $TableLogsToday,
    $TableNotifications,
    $Device,
    $DeviceMeterDetailID,
    $CurrentDateTime
) {

    $NotificationCount = 0;


    /*
    |--------------------------------------------------------------------------
    | GET LATEST STATUS
    |--------------------------------------------------------------------------
    */

    $CurrentRow =
        $db->ExecuteQueryAndGetRow(
            "
            SELECT
                sl.TxnDate,
                sl.TxnFrom,
                sl.TxnTo,
                sl.PrvReading,
                sl.CurReading,
                sl.Consumption
            FROM `" . $TableLogsToday . "` sl

            INNER JOIN `" . $TableSensors . "` s
                ON sl.DeviceProtechSensorID =
                   s.DeviceProtechSensorID

            WHERE s.DeviceID =
                :DeviceID

              AND s.DeviceMeterDetailID =
                :DeviceMeterDetailID

              AND s.SensorName =
                'Unit Status'

              AND s.IsActive = 1

              AND sl.TxnDate <=
                :CurrentDateTime

            ORDER BY sl.TxnDate DESC

            LIMIT 1
            ",
            [
                ':DeviceID' =>
                    $Device['DeviceID'],

                ':DeviceMeterDetailID' =>
                    $DeviceMeterDetailID,

                ':CurrentDateTime' =>
                    $CurrentDateTime
            ]
        );


    if (empty($CurrentRow)) {

        return 0;
    }


    $CurrentValue =
        GetSensorReading(
            $CurrentRow
        );


    $CurrentStatus =
        ConvertDGStatus(
            $CurrentValue
        );


    /*
    |--------------------------------------------------------------------------
    | GET PREVIOUS STATUS
    |--------------------------------------------------------------------------
    */

    $PreviousRow =
        $db->ExecuteQueryAndGetRow(
            "
            SELECT
                sl.TxnDate,
                sl.PrvReading,
                sl.CurReading,
                sl.Consumption
            FROM `" . $TableLogsToday . "` sl

            INNER JOIN `" . $TableSensors . "` s
                ON sl.DeviceProtechSensorID =
                   s.DeviceProtechSensorID

            WHERE s.DeviceID =
                :DeviceID

              AND s.DeviceMeterDetailID =
                :DeviceMeterDetailID

              AND s.SensorName =
                'Unit Status'

              AND s.IsActive = 1

              AND sl.TxnDate <
                :TxnDate

            ORDER BY sl.TxnDate DESC

            LIMIT 1
            ",
            [
                ':DeviceID' =>
                    $Device['DeviceID'],

                ':DeviceMeterDetailID' =>
                    $DeviceMeterDetailID,

                ':TxnDate' =>
                    $CurrentRow['TxnDate']
            ]
        );


    /*
    |--------------------------------------------------------------------------
    | FIRST STATUS
    |--------------------------------------------------------------------------
    */

    if (empty($PreviousRow)) {

        if ($CurrentStatus == 1) {

            $AlertName = 'DG ON';
            $AlertType = 'DG_ON';
            $AlertValue = 1;

            $Message =
                'DG ' .
                $Device['DeviceCode'] .
                ' is turned ON.';

        } else {

            $AlertName = 'DG OFF';
            $AlertType = 'DG_OFF';
            $AlertValue = 0;

            $Message =
                'DG ' .
                $Device['DeviceCode'] .
                ' is turned OFF.';
        }


        $Inserted =
            CreateDGNotification(
                $db,
                $TableNotifications,
                $Device,
                $DeviceMeterDetailID,
                $AlertName,
                $AlertType,
                $Message,
                $AlertValue,
                null,
                null,
                $CurrentRow['TxnDate']
            );


        if ($Inserted) {

            $NotificationCount++;
        }


        return $NotificationCount;
    }


    $PreviousValue =
        GetSensorReading(
            $PreviousRow
        );


    $PreviousStatus =
        ConvertDGStatus(
            $PreviousValue
        );


    /*
    |--------------------------------------------------------------------------
    | OFF -> ON
    |--------------------------------------------------------------------------
    */

    if (
        $PreviousStatus == 0 &&
        $CurrentStatus == 1
    ) {

        $Message =
            'DG ' .
            $Device['DeviceCode'] .
            ' is turned ON.';


        $Inserted =
            CreateDGNotification(
                $db,
                $TableNotifications,
                $Device,
                $DeviceMeterDetailID,
                'DG ON',
                'DG_ON',
                $Message,
                1,
                null,
                null,
                $CurrentRow['TxnDate']
            );


        if ($Inserted) {

            $NotificationCount++;
        }
    }


    /*
    |--------------------------------------------------------------------------
    | ON -> OFF
    |--------------------------------------------------------------------------
    */

    elseif (
        $PreviousStatus == 1 &&
        $CurrentStatus == 0
    ) {

        $Message =
            'DG ' .
            $Device['DeviceCode'] .
            ' is turned OFF.';


        $Inserted =
            CreateDGNotification(
                $db,
                $TableNotifications,
                $Device,
                $DeviceMeterDetailID,
                'DG OFF',
                'DG_OFF',
                $Message,
                0,
                null,
                null,
                $CurrentRow['TxnDate']
            );


        if ($Inserted) {

            $NotificationCount++;
        }
    }


    return $NotificationCount;
}


/*
|--------------------------------------------------------------------------
| FUNCTION
| FUEL ADDED / REMOVED
|--------------------------------------------------------------------------
*/

function ProcessDGFuelAlert(
    $db,
    $TableSensors,
    $TableLogsToday,
    $TableNotifications,
    $Device,
    $DeviceMeterDetailID,
    $FuelChangeThreshold,
    $CurrentDateTime
) {

    $NotificationCount = 0;


    /*
    |--------------------------------------------------------------------------
    | GET RECENT FUEL READINGS
    |--------------------------------------------------------------------------
    |
    | Fuel events are processed using the latest readings.
    | We use PrvReading / CurReading.
    |
    */

    $Rows =
        $db->ExecuteQueryAndGetArray(
            "
            SELECT
                sl.TxnDate,
                sl.TxnFrom,
                sl.TxnTo,
                sl.PrvReading,
                sl.CurReading
            FROM `" . $TableLogsToday . "` sl

            INNER JOIN `" . $TableSensors . "` s
                ON sl.DeviceProtechSensorID =
                   s.DeviceProtechSensorID

            WHERE s.DeviceID =
                :DeviceID

              AND s.DeviceMeterDetailID =
                :DeviceMeterDetailID

              AND s.SensorName =
                'Fuel Level'

              AND s.IsActive = 1

              AND sl.TxnDate <=
                :CurrentDateTime

            ORDER BY sl.TxnDate DESC

            LIMIT 20
            ",
            [
                ':DeviceID' =>
                    $Device['DeviceID'],

                ':DeviceMeterDetailID' =>
                    $DeviceMeterDetailID,

                ':CurrentDateTime' =>
                    $CurrentDateTime
            ]
        );


    if (empty($Rows)) {

        return 0;
    }


    /*
    |--------------------------------------------------------------------------
    | PROCESS FUEL CHANGES
    |--------------------------------------------------------------------------
    */

    foreach ($Rows as $Row) {

        $PreviousFuel =
            (float)$Row['PrvReading'];

        $CurrentFuel =
            (float)$Row['CurReading'];


        if (
            $PreviousFuel <= 0 ||
            $CurrentFuel <= 0
        ) {

            continue;
        }


        $Difference =
            $CurrentFuel -
            $PreviousFuel;


        /*
        |--------------------------------------------------------------------------
        | FUEL ADDED
        |--------------------------------------------------------------------------
        */

        if (
            $Difference >
            $FuelChangeThreshold
        ) {

            $FuelAdded =
                round(
                    $Difference,
                    2
                );


            $Message =
                'Fuel added to DG ' .
                $Device['DeviceCode'] .
                ': ' .
                number_format(
                    $FuelAdded,
                    2
                ) .
                ' L.';


            $Inserted =
                CreateDGNotification(
                    $db,
                    $TableNotifications,
                    $Device,
                    $DeviceMeterDetailID,
                    'Fuel Added',
                    'FUEL_ADDED',
                    $Message,
                    $FuelAdded,
                    $FuelChangeThreshold,
                    'L',
                    $Row['TxnDate']
                );


            if ($Inserted) {

                $NotificationCount++;
            }


            continue;
        }


        /*
        |--------------------------------------------------------------------------
        | FUEL REMOVED
        |--------------------------------------------------------------------------
        */

        if (
            $Difference <
            -$FuelChangeThreshold
        ) {


            /*
            |--------------------------------------------------------------------------
            | GET STATUS AT FUEL EVENT
            |--------------------------------------------------------------------------
            */

            $StatusRow =
                $db->ExecuteQueryAndGetRow(
                    "
                    SELECT
                        sl.TxnDate,
                        sl.PrvReading,
                        sl.CurReading,
                        sl.Consumption
                    FROM `" . $TableLogsToday . "` sl

                    INNER JOIN `" . $TableSensors . "` s
                        ON sl.DeviceProtechSensorID =
                           s.DeviceProtechSensorID

                    WHERE s.DeviceID =
                        :DeviceID

                      AND s.DeviceMeterDetailID =
                        :DeviceMeterDetailID

                      AND s.SensorName =
                        'Unit Status'

                      AND s.IsActive = 1

                      AND sl.TxnDate <=
                        :TxnDate

                    ORDER BY sl.TxnDate DESC

                    LIMIT 1
                    ",
                    [
                        ':DeviceID' =>
                            $Device['DeviceID'],

                        ':DeviceMeterDetailID' =>
                            $DeviceMeterDetailID,

                        ':TxnDate' =>
                            $Row['TxnDate']
                    ]
                );


            if (empty($StatusRow)) {

                continue;
            }


            $StatusValue =
                GetSensorReading(
                    $StatusRow
                );


            $DGStatus =
                ConvertDGStatus(
                    $StatusValue
                );


            /*
            |--------------------------------------------------------------------------
            | FUEL REMOVED ONLY WHEN DG OFF
            |--------------------------------------------------------------------------
            */

            if ($DGStatus != 0) {

                continue;
            }


            $FuelRemoved =
                round(
                    abs($Difference),
                    2
                );


            $Message =
                'Fuel removed from DG ' .
                $Device['DeviceCode'] .
                ': ' .
                number_format(
                    $FuelRemoved,
                    2
                ) .
                ' L.';


            $Inserted =
                CreateDGNotification(
                    $db,
                    $TableNotifications,
                    $Device,
                    $DeviceMeterDetailID,
                    'Fuel Removed',
                    'FUEL_REMOVED',
                    $Message,
                    $FuelRemoved,
                    $FuelChangeThreshold,
                    'L',
                    $Row['TxnDate']
                );


            if ($Inserted) {

                $NotificationCount++;
            }
        }
    }


    return $NotificationCount;
}


/*
|--------------------------------------------------------------------------
| FUNCTION
| LOW VOLTAGE
|--------------------------------------------------------------------------
*/

function ProcessDGLowVoltageAlert(
    $db,
    $TableSensors,
    $TableLogsToday,
    $TableNotifications,
    $Device,
    $DeviceMeterDetailID,
    $LowVoltageThreshold,
    $CurrentDateTime
) {

    $NotificationCount = 0;


    /*
    |--------------------------------------------------------------------------
    | GET LATEST BATTERY READING
    |--------------------------------------------------------------------------
    |
    | IMPORTANT:
    | No 5-minute filter.
    |
    */

    $Row =
        $db->ExecuteQueryAndGetRow(
            "
            SELECT
                sl.TxnDate,
                sl.TxnFrom,
                sl.TxnTo,
                sl.PrvReading,
                sl.CurReading
            FROM `" . $TableLogsToday . "` sl

            INNER JOIN `" . $TableSensors . "` s
                ON sl.DeviceProtechSensorID =
                   s.DeviceProtechSensorID

            WHERE s.DeviceID =
                :DeviceID

              AND s.DeviceMeterDetailID =
                :DeviceMeterDetailID

              AND s.SensorName =
                'Battery'

              AND s.IsActive = 1

              AND sl.TxnDate <=
                :CurrentDateTime

            ORDER BY sl.TxnDate DESC

            LIMIT 1
            ",
            [
                ':DeviceID' =>
                    $Device['DeviceID'],

                ':DeviceMeterDetailID' =>
                    $DeviceMeterDetailID,

                ':CurrentDateTime' =>
                    $CurrentDateTime
            ]
        );


    /*
    |--------------------------------------------------------------------------
    | NO BATTERY DATA
    |--------------------------------------------------------------------------
    */

    if (empty($Row)) {

        echo "LOW VOLTAGE : No Battery reading found." .
            PHP_EOL;

        return 0;
    }


    $Voltage =
        (float)$Row['CurReading'];


    echo "Battery Voltage : " .
        number_format(
            $Voltage,
            2
        ) .
        " V" .
        PHP_EOL;

    echo "Low Voltage Threshold : " .
        number_format(
            $LowVoltageThreshold,
            2
        ) .
        " V" .
        PHP_EOL;


    /*
    |--------------------------------------------------------------------------
    | INVALID VALUE
    |--------------------------------------------------------------------------
    */

    if ($Voltage <= 0) {

        return 0;
    }


    /*
    |--------------------------------------------------------------------------
    | VOLTAGE NORMAL
    |--------------------------------------------------------------------------
    */

    if (
        $Voltage >=
        $LowVoltageThreshold
    ) {

        echo "Battery Voltage : NORMAL" .
            PHP_EOL;

        return 0;
    }


    /*
    |--------------------------------------------------------------------------
    | LOW VOLTAGE
    |--------------------------------------------------------------------------
    */

    echo "Battery Voltage : LOW" .
        PHP_EOL;


    /*
    |--------------------------------------------------------------------------
    | CHECK ACTIVE LOW VOLTAGE ALERT
    |--------------------------------------------------------------------------
    |
    | Prevent duplicate notification every cron execution.
    |
    */

    $ExistingAlert =
        $db->ExecuteQueryAndGetRow(
            "
            SELECT
                NotificationID
            FROM `" . $TableNotifications . "`

            WHERE DeviceID =
                :DeviceID

              AND DeviceMeterDetailID =
                :DeviceMeterDetailID

              AND AlertType =
                'LOW_VOLTAGE'

              AND Status =
                'Active'

            ORDER BY NotificationID DESC

            LIMIT 1
            ",
            [
                ':DeviceID' =>
                    $Device['DeviceID'],

                ':DeviceMeterDetailID' =>
                    $DeviceMeterDetailID
            ]
        );


    if (!empty($ExistingAlert)) {

        echo "Low Voltage notification already active." .
            PHP_EOL;

        return 0;
    }


    /*
    |--------------------------------------------------------------------------
    | CREATE ALERT
    |--------------------------------------------------------------------------
    */

    $Message =
        'Low battery voltage detected for DG ' .
        $Device['DeviceCode'] .
        ': ' .
        number_format(
            $Voltage,
            2
        ) .
        ' V.';


    $Inserted =
        CreateDGNotification(
            $db,
            $TableNotifications,
            $Device,
            $DeviceMeterDetailID,
            'Low Voltage',
            'LOW_VOLTAGE',
            $Message,
            $Voltage,
            $LowVoltageThreshold,
            'V',
            $Row['TxnDate']
        );


    if ($Inserted) {

        $NotificationCount++;
    }


    return $NotificationCount;
}


/*
|--------------------------------------------------------------------------
| FUNCTION
| GET SENSOR READING
|--------------------------------------------------------------------------
*/

function GetSensorReading($Row)
{

    if (
        isset($Row['CurReading']) &&
        $Row['CurReading'] !== null &&
        $Row['CurReading'] !== ''
    ) {

        return $Row['CurReading'];
    }


    if (
        isset($Row['Consumption']) &&
        $Row['Consumption'] !== null &&
        $Row['Consumption'] !== ''
    ) {

        return $Row['Consumption'];
    }


    return null;
}


/*
|--------------------------------------------------------------------------
| FUNCTION
| CONVERT DG STATUS
|--------------------------------------------------------------------------
*/

function ConvertDGStatus($Value)
{

    $Value =
        strtoupper(
            trim(
                (string)$Value
            )
        );


    /*
    |--------------------------------------------------------------------------
    | ON
    |--------------------------------------------------------------------------
    */

    if (
        $Value === '1' ||
        $Value === 'ON' ||
        $Value === 'RUNNING' ||
        $Value === 'START'
    ) {

        return 1;
    }


    /*
    |--------------------------------------------------------------------------
    | OFF
    |--------------------------------------------------------------------------
    */

    if (
        $Value === '0' ||
        $Value === 'OFF' ||
        $Value === 'STOPPED' ||
        $Value === 'STOP'
    ) {

        return 0;
    }


    /*
    |--------------------------------------------------------------------------
    | NUMERIC
    |--------------------------------------------------------------------------
    */

    if (is_numeric($Value)) {

        return
            ((float)$Value > 0)
                ? 1
                : 0;
    }


    return 0;
}


/*
|--------------------------------------------------------------------------
| FUNCTION
| CREATE DG NOTIFICATION
|--------------------------------------------------------------------------
*/

function CreateDGNotification(
    $db,
    $TableNotifications,
    $Device,
    $DeviceMeterDetailID,
    $AlertName,
    $AlertType,
    $AlertMessage,
    $AlertValue = null,
    $ThresholdValue = null,
    $Unit = null,
    $EventDate = null
) {


    /*
    |--------------------------------------------------------------------------
    | EVENT DATE
    |--------------------------------------------------------------------------
    */

    if (empty($EventDate)) {

        $EventDate =
            date(
                'Y-m-d H:i:s'
            );
    }


    /*
    |--------------------------------------------------------------------------
    | CHECK DUPLICATE
    |--------------------------------------------------------------------------
    */

    $Existing =
        $db->ExecuteQueryAndGetRow(
            "
            SELECT
                NotificationID
            FROM `" . $TableNotifications . "`

            WHERE DeviceID =
                :DeviceID

              AND DeviceMeterDetailID =
                :DeviceMeterDetailID

              AND AlertType =
                :AlertType

              AND EventDate =
                :EventDate

            LIMIT 1
            ",
            [
                ':DeviceID' =>
                    $Device['DeviceID'],

                ':DeviceMeterDetailID' =>
                    $DeviceMeterDetailID,

                ':AlertType' =>
                    $AlertType,

                ':EventDate' =>
                    $EventDate
            ]
        );


    if (!empty($Existing)) {

        return false;
    }


    /*
    |--------------------------------------------------------------------------
    | INSERT NOTIFICATION
    |--------------------------------------------------------------------------
    */

    $db->ExecuteQuery(
        "
        INSERT INTO `" .
        $TableNotifications .
        "`
        (
            DeviceID,
            DeviceMeterDetailID,

            AlertName,
            AlertType,
            AlertMessage,

            AlertValue,
            ThresholdValue,
            Unit,

            ReadStatus,
            Status,

            EventDate,
            CreatedDate,
            UpdatedDate
        )
        VALUES
        (
            :DeviceID,
            :DeviceMeterDetailID,

            :AlertName,
            :AlertType,
            :AlertMessage,

            :AlertValue,
            :ThresholdValue,
            :Unit,

            0,
            'Active',

            :EventDate,
            :CreatedDate,
            NULL
        )
        ",
        [
            ':DeviceID' =>
                $Device['DeviceID'],

            ':DeviceMeterDetailID' =>
                $DeviceMeterDetailID,

            ':AlertName' =>
                $AlertName,

            ':AlertType' =>
                $AlertType,

            ':AlertMessage' =>
                $AlertMessage,

            ':AlertValue' =>
                $AlertValue,

            ':ThresholdValue' =>
                $ThresholdValue,

            ':Unit' =>
                $Unit,

            ':EventDate' =>
                $EventDate,

            ':CreatedDate' =>
                date('Y-m-d H:i:s')
        ]
    );


    /*
    |--------------------------------------------------------------------------
    | GET INSERT ID
    |--------------------------------------------------------------------------
    */

    $NotificationID =
        $db->lastInsertId();


    /*
    |--------------------------------------------------------------------------
    | OUTPUT
    |--------------------------------------------------------------------------
    */

    echo PHP_EOL;

    echo "ALERT CREATED" .
        PHP_EOL;

    echo "Device       : " .
        $Device['DeviceCode'] .
        PHP_EOL;

    echo "Alert        : " .
        $AlertName .
        PHP_EOL;

    echo "Message      : " .
        $AlertMessage .
        PHP_EOL;

    echo "Event Date   : " .
        $EventDate .
        PHP_EOL;


    /*
    |--------------------------------------------------------------------------
    | SEND FIREBASE PUSH
    |--------------------------------------------------------------------------
    */

    $FCMToken =
        trim(
            (string)(
                $Device['FCMToken']
                ?? ''
            )
        );


    if ($FCMToken !== '') {

        $PushResult =
            SendFirebasePushNotification(
                $FCMToken,
                $AlertName,
                $AlertMessage,
                [
                    'notification_id' =>
                        (string)$NotificationID,

                    'device_id' =>
                        (string)$Device['DeviceID'],

                    'meter_id' =>
                        (string)$DeviceMeterDetailID,

                    'alert_type' =>
                        $AlertType,

                    'alert_name' =>
                        $AlertName,

                    'alert_value' =>
                        $AlertValue !== null
                            ? (string)$AlertValue
                            : '',

                    'threshold' =>
                        $ThresholdValue !== null
                            ? (string)$ThresholdValue
                            : '',

                    'unit' =>
                        $Unit ?? '',

                    'status' =>
                        'Active'
                ]
            );


        if ($PushResult) {

            echo "FCM Push      : SENT" .
                PHP_EOL;

        } else {

            echo "FCM Push      : FAILED" .
                PHP_EOL;
        }

    } else {

        echo "FCM Push      : No FCM token" .
            PHP_EOL;
    }


    return true;
}


/*
|--------------------------------------------------------------------------
| FUNCTION
| SEND FIREBASE FCM PUSH
|--------------------------------------------------------------------------
*/

function SendFirebasePushNotification(
    $FCMToken,
    $Title,
    $Body,
    $Data = []
) {

    global
        $FirebaseProjectID,
        $FirebaseServiceAccount;


    /*
    |--------------------------------------------------------------------------
    | SERVICE ACCOUNT CHECK
    |--------------------------------------------------------------------------
    */

    if (
        !file_exists(
            $FirebaseServiceAccount
        )
    ) {

        echo "FCM Error: Service account file not found." .
            PHP_EOL;

        return false;
    }


    /*
    |--------------------------------------------------------------------------
    | LOAD SERVICE ACCOUNT
    |--------------------------------------------------------------------------
    */

    $ServiceAccount =
        json_decode(
            file_get_contents(
                $FirebaseServiceAccount
            ),
            true
        );


    if (
        empty($ServiceAccount['client_email']) ||
        empty($ServiceAccount['private_key'])
    ) {

        echo "FCM Error: Invalid service account." .
            PHP_EOL;

        return false;
    }


    /*
    |--------------------------------------------------------------------------
    | CREATE ACCESS TOKEN
    |--------------------------------------------------------------------------
    */

    try {

        $AccessToken =
            GetGoogleAccessToken(
                $ServiceAccount
            );

    } catch (Throwable $Exception) {

        echo "FCM Token Error: " .
            $Exception->getMessage() .
            PHP_EOL;

        return false;
    }


    /*
    |--------------------------------------------------------------------------
    | FCM URL
    |--------------------------------------------------------------------------
    */

    $URL =
        'https://fcm.googleapis.com/v1/projects/' .
        $FirebaseProjectID .
        '/messages:send';


    /*
    |--------------------------------------------------------------------------
    | PAYLOAD
    |--------------------------------------------------------------------------
    */

    $Payload = [

        'message' => [

            'token' =>
                $FCMToken,

            'notification' => [

                'title' =>
                    $Title,

                'body' =>
                    $Body
            ],

            'data' =>
                $Data,

            'android' => [

                'priority' =>
                    'high',

                'notification' => [

                    'sound' =>
                        'default',

                    'channel_id' =>
                        'dg_alerts',

                    'click_action' =>
                        'FLUTTER_NOTIFICATION_CLICK'
                ]
            ]
        ]
    ];


    /*
    |--------------------------------------------------------------------------
    | CURL
    |--------------------------------------------------------------------------
    */

    $ch =
        curl_init(
            $URL
        );


    curl_setopt(
        $ch,
        CURLOPT_POST,
        true
    );


    curl_setopt(
        $ch,
        CURLOPT_HTTPHEADER,
        [
            'Authorization: Bearer ' .
                $AccessToken,

            'Content-Type: application/json'
        ]
    );


    curl_setopt(
        $ch,
        CURLOPT_POSTFIELDS,
        json_encode(
            $Payload
        )
    );


    curl_setopt(
        $ch,
        CURLOPT_RETURNTRANSFER,
        true
    );


    curl_setopt(
        $ch,
        CURLOPT_TIMEOUT,
        30
    );


    $Response =
        curl_exec(
            $ch
        );


    $HTTPCode =
        curl_getinfo(
            $ch,
            CURLINFO_HTTP_CODE
        );


    $CurlError =
        curl_error(
            $ch
        );


    curl_close(
        $ch
    );


    /*
    |--------------------------------------------------------------------------
    | CURL ERROR
    |--------------------------------------------------------------------------
    */

    if ($CurlError !== '') {

        echo "FCM CURL Error: " .
            $CurlError .
            PHP_EOL;

        return false;
    }


    /*
    |--------------------------------------------------------------------------
    | RESPONSE
    |--------------------------------------------------------------------------
    */

    echo "FCM HTTP Code : " .
        $HTTPCode .
        PHP_EOL;


    if (
        $HTTPCode >= 200 &&
        $HTTPCode < 300
    ) {

        echo "FCM Response   : " .
            $Response .
            PHP_EOL;

        return true;
    }


    echo "FCM Response   : " .
        $Response .
        PHP_EOL;


    return false;
}


/*
|--------------------------------------------------------------------------
| FUNCTION
| GOOGLE ACCESS TOKEN
|--------------------------------------------------------------------------
*/

function GetGoogleAccessToken(
    $ServiceAccount
) {

    $Header = [

        'alg' =>
            'RS256',

        'typ' =>
            'JWT'
    ];


    $Now =
        time();


    $ClaimSet = [

        'iss' =>
            $ServiceAccount['client_email'],

        'scope' =>
            'https://www.googleapis.com/auth/firebase.messaging',

        'aud' =>
            'https://oauth2.googleapis.com/token',

        'iat' =>
            $Now,

        'exp' =>
            $Now + 3600
    ];


    $Base64Header =
        Base64UrlEncode(
            json_encode(
                $Header
            )
        );


    $Base64Claim =
        Base64UrlEncode(
            json_encode(
                $ClaimSet
            )
        );


    $UnsignedJWT =
        $Base64Header .
        '.' .
        $Base64Claim;


    $Signature = '';


    $Success =
        openssl_sign(
            $UnsignedJWT,
            $Signature,
            $ServiceAccount['private_key'],
            OPENSSL_ALGO_SHA256
        );


    if (!$Success) {

        throw new Exception(
            'Unable to sign Firebase JWT.'
        );
    }


    $JWT =
        $UnsignedJWT .
        '.' .
        Base64UrlEncode(
            $Signature
        );


    /*
    |--------------------------------------------------------------------------
    | REQUEST OAUTH TOKEN
    |--------------------------------------------------------------------------
    */

    $ch =
        curl_init(
            'https://oauth2.googleapis.com/token'
        );


    curl_setopt(
        $ch,
        CURLOPT_POST,
        true
    );


    curl_setopt(
        $ch,
        CURLOPT_POSTFIELDS,
        http_build_query(
            [
                'grant_type' =>
                    'urn:ietf:params:oauth:grant-type:jwt-bearer',

                'assertion' =>
                    $JWT
            ]
        )
    );


    curl_setopt(
        $ch,
        CURLOPT_RETURNTRANSFER,
        true
    );


    curl_setopt(
        $ch,
        CURLOPT_HTTPHEADER,
        [
            'Content-Type: application/x-www-form-urlencoded'
        ]
    );


    curl_setopt(
        $ch,
        CURLOPT_TIMEOUT,
        30
    );


    $Response =
        curl_exec(
            $ch
        );


    $HTTPCode =
        curl_getinfo(
            $ch,
            CURLINFO_HTTP_CODE
        );


    $CurlError =
        curl_error(
            $ch
        );


    curl_close(
        $ch
    );


    if ($CurlError !== '') {

        throw new Exception(
            'OAuth CURL Error: ' .
            $CurlError
        );
    }


    if (
        $HTTPCode < 200 ||
        $HTTPCode >= 300
    ) {

        throw new Exception(
            'OAuth Error: ' .
            $Response
        );
    }


    $TokenResponse =
        json_decode(
            $Response,
            true
        );


    if (
        empty(
            $TokenResponse['access_token']
        )
    ) {

        throw new Exception(
            'Firebase access token not received.'
        );
    }


    return
        $TokenResponse['access_token'];
}


/*
|--------------------------------------------------------------------------
| FUNCTION
| BASE64 URL ENCODE
|--------------------------------------------------------------------------
*/

function Base64UrlEncode(
    $Data
) {

    return
        rtrim(
            strtr(
                base64_encode(
                    $Data
                ),
                '+/',
                '-_'
            ),
            '='
        );
}