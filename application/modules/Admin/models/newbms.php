<?php
require 'vendor/autoload.php';

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;
use PHPMailer\PHPMailer\Exception;

require_once __DIR__ . '/vendor/phpmailer/src/Exception.php';
require_once __DIR__ . '/vendor/phpmailer/src/PHPMailer.php';
require_once __DIR__ . '/vendor/phpmailer/src/SMTP.php';
class NEWBMS
{
    private $db;
    private $UID;
    private $UserTypeCode;
    private $Platform;
    private $IsTechnician;
    private $UserRoleID;
    private $CreatedDate;
    private $DbSlug;
    private $SubDomain;
    private $DbSlugNotRequiredTableNames;

    function setUID($UID)
    {
        $this->UID = $UID;
    }
    function getUID()
    {
        return $this->UID;
    }
    function setIsTechnician($IsTechnician)
    {
        $this->IsTechnician = $IsTechnician;
    }
    function getIsTechnician()
    {
        return $this->IsTechnician;
    }
    function setUserTypeCode($UserTypeCode)
    {
        $this->UserTypeCode = $UserTypeCode;
    }
    function getUserTypeCode()
    {
        return $this->UserTypeCode;
    }
    function setPlatform($Platform)
    {
        $this->Platform = $Platform;
    }
    function getPlatform()
    {
        return $this->Platform;
    }
    function setUserRoleID($UserRoleID)
    {
        $this->UserRoleID = $UserRoleID;
    }
    function getUserRoleID()
    {
        return $this->UserRoleID;
    }
    function setSubDomain($SubDomain)
    {
        $this->SubDomain = $SubDomain;
    }
    function getSubDomain()
    {
        return $this->SubDomain;
    }
    function setDbSlug($DbSlug)
    {
        $this->DbSlug = $DbSlug;
    }
    function getDbSlug()
    {
        return $this->DbSlug;
    }
    function setDbSlugNotRequiredTableNames($dbSlugNotRequiredTableNames)
    {
        $this->DbSlugNotRequiredTableNames = $dbSlugNotRequiredTableNames;
    }
    function getDbSlugNotRequiredTableNames()
    {
        return $this->DbSlugNotRequiredTableNames;
    }
    public function __construct()
    {
        $this->db = new DbConnect();
        $this->CreatedDate = date('Y-m-d H:i:s');
    }
    private function getDynamicTableName($tableName)
    {
        if (!in_array($tableName, $this->DbSlugNotRequiredTableNames)) {
            return $this->DbSlug . '_' . $tableName;
        } else {
            return $tableName;
        }
    }
    

    public function GetBMSCategories($SourceID, $AccessLevelCode)
    {
        try {
            $result = $this->db->ExecuteQueryAndGetArray('SELECT CategoryID, CategoryCode, CategoryName FROM `' . $this->getDynamicTableName('newbms_categories') . '` WHERE SourceID = :SourceID AND AccessLevelCode = :AccessLevelCode AND IsActive = 1;', array(':SourceID' => $SourceID, ':AccessLevelCode' => $AccessLevelCode));

            return $result;
        } catch (PDOException $Exception) {
            throw new Exception($Exception->getMessage());
        }
    }

    public function GetBMSDeviceTypesByCategoryID($CategoryID)
    {
        try {
            $result = $this->db->ExecuteQueryAndGetArray('SELECT DeviceTypeID, DeviceTypeCode, DeviceType FROM `' . $this->getDynamicTableName('newbms_devicetypes') . '` WHERE CategoryID = :CategoryID AND IsActive = 1 ORDER BY DisplayOrder ASC;', array(':CategoryID' => $CategoryID));

            return $result;
        } catch (PDOException $Exception) {
            throw new Exception($Exception->getMessage());
        }
    }

    public function GetBMSDashboardDetails($SourceID, $AccessLevelCode, $CategoryID, $DeviceTypeID, $FromDate, $ToDate, $IsGraph = 0)
    {
        try {
            $result = [];
            if(!$DeviceTypeID > 0){
                if($CategoryID > 0){
                    $result['device_types'] = $this->GetBMSDeviceTypesByCategoryID($CategoryID);
                }else{
                    $result['categories'] = $this->GetBMSCategories($SourceID, $AccessLevelCode);
                    if(!empty($result['categories']) && isset($result['categories'][0]['CategoryID'])){
                        $result['device_types'] = $this->GetBMSDeviceTypesByCategoryID($result['categories'][0]['CategoryID']);
                    }
                }
            }

            if($DeviceTypeID > 0){
                $DeviceTypeCode = $this->db->ExecuteQueryAndGetColumn('SELECT DeviceTypeCode FROM `' . $this->getDynamicTableName('newbms_devicetypes') . '` WHERE DeviceTypeID = :DeviceTypeID AND IsActive = 1', array(':DeviceTypeID' => $DeviceTypeID));

                if($DeviceTypeCode == 'EM'){
                    $result = $this->GetBMSEnergyMeterDetails($DeviceTypeID, $FromDate, $ToDate, $IsGraph);
                }

                if($DeviceTypeCode == 'DG'){
                    $result = $this->GetBMSDGSetDetails($DeviceTypeID);
                }
            }

            return $result;
        } catch (PDOException $Exception) {
            throw new Exception($Exception->getMessage());
        }
    }

    private function GetBMSEnergyMeterDetails($DeviceTypeID, $FromDate, $ToDate, $IsGraph)
    {
        try {
            $result = [];
            if($IsGraph == '0'){
                $result['list'] = $this->db->ExecuteQueryAndGetArray('SELECT DISTINCT mp.DeviceMeterDetailID, mp.UtilityName, COALESCE(ROUND(SUM(CASE WHEN sp.SensorName = "kWh" THEN slt.Consumption ELSE 0 END), 2), 0.00) AS Today, COALESCE(ROUND((SELECT SUM(Consumption) FROM `' . $this->getDynamicTableName('newbms_device_sensor_logs_daily') . '` WHERE DeviceProtechSensorID = sp.DeviceProtechSensorID AND DATE(TxnFrom) = :Yesterday), 2), 0.00) AS Yesterday, COALESCE(ROUND((SELECT SUM(Consumption) FROM `' . $this->getDynamicTableName('newbms_device_sensor_logs_daily') . '` WHERE DeviceProtechSensorID = sp.DeviceProtechSensorID AND DATE_FORMAT(TxnFrom, "%Y-%m") = :CurrentMonthAndYear), 2), 0.00) AS ThisMonth, COALESCE(ROUND((SELECT SUM(Consumption) FROM `' . $this->getDynamicTableName('newbms_device_sensor_logs_daily') . '` WHERE DeviceProtechSensorID = sp.DeviceProtechSensorID AND DATE_FORMAT(TxnFrom, "%Y-%m") = :CurrentMonthAndYear) / :CurrentDay, 2), 0.00) AS AvgPerDay, ROUND(SUM(CASE WHEN sp.SensorName = "kW" THEN slt.Consumption ELSE 0 END), 2) AS CurrentKW, ROUND(SUM(CASE WHEN sp.SensorName = "PF" THEN slt.Consumption ELSE 0 END), 2) AS PF, ROUND(SUM(CASE WHEN sp.SensorName = "KVA" THEN slt.Consumption ELSE 0 END), 2) AS kVA, ROUND(SUM(CASE WHEN sp.SensorName = "KVAH" THEN slt.Consumption ELSE 0 END), 2) AS kVAH, ROUND(SUM(CASE WHEN sp.SensorName = "Voltage_1" THEN slt.Consumption ELSE 0 END), 2) AS Voltage_1, ROUND(SUM(CASE WHEN sp.SensorName = "Voltage_2" THEN slt.Consumption ELSE 0 END), 2) AS Voltage_2, ROUND(SUM(CASE WHEN sp.SensorName = "Voltage_3" THEN slt.Consumption ELSE 0 END), 2) AS Voltage_3, ROUND(SUM(CASE WHEN sp.SensorName = "Current_1" THEN slt.Consumption ELSE 0 END), 2) AS Current_1, ROUND(SUM(CASE WHEN sp.SensorName = "Current_2" THEN slt.Consumption ELSE 0 END), 2) AS Current_2, ROUND(SUM(CASE WHEN sp.SensorName = "Current_3" THEN slt.Consumption ELSE 0 END), 2) AS Current_3 FROM `' . $this->getDynamicTableName('newbms_devices') . '` AS d INNER JOIN `' . $this->getDynamicTableName('newbms_device_meterdetails') . '` AS mp ON mp.DeviceID = d.DeviceID AND mp.IsActive = 1 LEFT JOIN `' . $this->getDynamicTableName('newbms_device_sensors') . '` AS sp ON mp.DeviceMeterDetailID = sp.DeviceMeterDetailID AND sp.IsActive = 1 LEFT JOIN `' . $this->getDynamicTableName('newbms_device_sensor_logs_today') . '` AS slt ON slt.DeviceProtechSensorID = sp.DeviceProtechSensorID WHERE d.DeviceTypeID = :DeviceTypeID AND d.IsActive = 1 AND slt.TxnDate BETWEEN :StartDate AND :EndDate GROUP BY d.DeviceID', array(':DeviceTypeID' => $DeviceTypeID, ':Yesterday' => date('Y-m-d', strtotime('-1 days')), ':CurrentMonthAndYear' => date('Y-m'), ':CurrentDay' => date('d'),':StartDate' => date('Y-m-d') . ' 00:00:00', ':EndDate' => date('Y-m-d') . ' 23:59:59'));  
            }

            if($FromDate == '' && $ToDate == ''){
                $FromDate = date('Y-m-d');
                $ToDate = date('Y-m-d');
            }
            $result['chart'] = $this->db->ExecuteQueryAndGetArray('SELECT DISTINCT mp.DeviceMeterDetailID, mp.UtilityName, ROUND(SUM(CASE WHEN sp.SensorName = "kWh" THEN slt.Consumption ELSE 0 END), 2) AS Consumption FROM `' . $this->getDynamicTableName('newbms_devices') . '` AS d INNER JOIN `' . $this->getDynamicTableName('newbms_device_meterdetails') . '` AS mp ON mp.DeviceID = d.DeviceID AND mp.IsActive = 1 LEFT JOIN `' . $this->getDynamicTableName('newbms_device_sensors') . '` AS sp ON mp.DeviceMeterDetailID = sp.DeviceMeterDetailID AND sp.IsActive = 1 LEFT JOIN `' . $this->getDynamicTableName('newbms_device_sensor_logs_today') . '` AS slt ON slt.DeviceProtechSensorID = sp.DeviceProtechSensorID WHERE d.DeviceTypeID = :DeviceTypeID AND d.IsActive = 1 AND slt.TxnDate BETWEEN :StartDate AND :EndDate GROUP BY d.DeviceID', array(':DeviceTypeID' => $DeviceTypeID, ':StartDate' => $FromDate . ' 00:00:00', ':EndDate' => $ToDate . ' 23:59:59'));

            return $result;
        } catch (PDOException $Exception) {
            throw new Exception($Exception->getMessage());
        }
    }

    private function GetBMSDGSetDetails($DeviceTypeID)
    {
        try {

            $result['list'] = $this->db->ExecuteQueryAndGetArray('SELECT mp.DeviceMeterDetailID, mp.UtilityName, d.DeviceID, d.DeviceCode, d.DeviceName, mp.TankCapacity FROM `' . $this->getDynamicTableName('newbms_devices') . '` d INNER JOIN `' . $this->getDynamicTableName('newbms_device_meterdetails') . '` AS mp ON mp.DeviceID = d.DeviceID AND mp.IsActive = 1 WHERE d.DeviceTypeID = :DeviceTypeID AND d.IsActive = 1', array(':DeviceTypeID' => $DeviceTypeID));
            foreach($result['list'] as &$Device){
                $Device['values'] = $this->db->ExecuteQueryAndGetRow("SELECT 

                    (SELECT slt.Consumption FROM `" . $this->getDynamicTableName('newbms_device_sensor_logs_today') . "` slt INNER JOIN `" . $this->getDynamicTableName('newbms_device_sensors') . "` sp ON slt.DeviceProtechSensorID = sp.DeviceProtechSensorID WHERE sp.DeviceID = :DeviceID AND sp.SensorName = 'Fuel Level' ORDER BY slt.TxnDate ASC LIMIT 1) AS FuelLevelStart,
        
                    (SELECT slt.Consumption FROM `" . $this->getDynamicTableName('newbms_device_sensor_logs_today') . "` slt INNER JOIN `" . $this->getDynamicTableName('newbms_device_sensors') . "` sp ON slt.DeviceProtechSensorID = sp.DeviceProtechSensorID WHERE sp.DeviceID = :DeviceID AND sp.SensorName = 'Fuel Level' ORDER BY slt.TxnDate DESC LIMIT 1) AS FuelLevelEnd,
        
                    SUM(CASE WHEN sp.SensorName = 'DG_Running_Time' THEN slt.Consumption END) AS RunningHours,
    
                    SUM(CASE WHEN sp.SensorName = 'Fuel Filled' THEN slt.Consumption END) AS FuelAdded,
    
                    (SELECT slt.Consumption FROM `" . $this->getDynamicTableName('newbms_device_sensor_logs_today') . "` slt INNER JOIN `" . $this->getDynamicTableName('newbms_device_sensors') . "` sp ON slt.DeviceProtechSensorID = sp.DeviceProtechSensorID WHERE sp.DeviceID = :DeviceID AND sp.SensorName = 'Battery' ORDER BY slt.TxnDate DESC LIMIT 1) AS Voltage,
    
                    (SELECT IF(slt.Consumption = 1, 'ON', 'OFF') FROM `" . $this->getDynamicTableName('newbms_device_sensor_logs_today') . "` slt INNER JOIN `" . $this->getDynamicTableName('newbms_device_sensors') . "` sp ON slt.DeviceProtechSensorID = sp.DeviceProtechSensorID WHERE sp.DeviceID = :DeviceID AND sp.SensorName = 'Battery' ORDER BY slt.TxnDate DESC LIMIT 1) AS Status,
        
                    SUM(CASE WHEN sp.SensorName = 'Fuel Level' AND slt.TxnDate NOT IN ( 
                        SELECT DISTINCT TxnDate FROM `" . $this->getDynamicTableName('newbms_device_sensor_logs_today') . "` WHERE SensorName = 'DG_Running_Time' AND Consumption > 0
                    ) AND (slt.PrvReading - slt.CurReading) > 3 THEN (slt.PrvReading - slt.CurReading) ELSE 0 END) AS FuelRemoved

                    FROM `" . $this->getDynamicTableName('newbms_device_sensor_logs_today') . "` slt INNER JOIN `" . $this->getDynamicTableName('newbms_device_sensors') . "` sp ON slt.DeviceProtechSensorID = sp.DeviceProtechSensorID WHERE sp.DeviceID = :DeviceID AND slt.TxnDate BETWEEN :StartDate AND :EndDate GROUP BY sp.DeviceID", array(':DeviceID' => $Device['DeviceID'], ':StartDate' => date('Y-m-d') . ' 00:00:00', ':EndDate' => date('Y-m-d') . ' 23:59:59')
                );

                $Device['values']['RunningHours'] = floor($Device['values']['RunningHours'] / 60) . ':' . ($Device['values']['RunningHours'] - floor($Device['values']['RunningHours'] / 60) * 60);

                $FuelConsume = round($Device['values']['FuelLevelStart'] + $Device['values']['FuelAdded'] - $Device['values']['FuelLevelEnd'] - $Device['values']['FuelRemoved'], 2);

                if ($FuelConsume <= 0 || $Device['values']['RunningHours'] == "0:0") {
                    $Economy = 0;
                    $Device['values']['FuelConsume'] = 0;
                } else {
                    $Device['values']['FuelConsume'] = $FuelConsume;
                    $rs = explode(":", $Device['values']['RunningHours']);
                    $hrs = $rs[0];
                    $mins = $rs[1];
                    $total_mins = ($hrs * 60) + $mins;
                    $Economy = ($total_mins != 0) ? round(($Device['values']['FuelConsume'] / $total_mins) * 60, 2) : 0;
                }
                $Device['values']['Economy'] = $Economy;
                $Device['values']['AvailableFuel'] = $Device['values']['FuelLevelEnd'];
                $Device['values']['FilledPercentage'] = ($Device['TankCapacity'] > 0) ? round(($Device['values']['FuelLevelEnd'] / $Device['TankCapacity']) * 100) : 0;

                $Device['chart'] = $this->db->ExecuteQueryAndGetArray("SELECT DATE(slt.TxnFrom) AS TxnDate, SUM(slt.Consumption) AS RunningHours FROM `" . $this->getDynamicTableName('newbms_device_sensor_logs_daily') . "` slt INNER JOIN `" . $this->getDynamicTableName('newbms_device_sensors') . "` sp ON slt.DeviceProtechSensorID = sp.DeviceProtechSensorID WHERE sp.DeviceID = :DeviceID AND sp.SensorName = 'DG_Running_Time' AND slt.TxnFrom >= :StartDate AND slt.TxnFrom <= :EndDate GROUP BY DATE(slt.TxnFrom) ORDER BY slt.TxnFrom ASC", array(':DeviceID' => $Device['DeviceID'], ':StartDate' => date('Y-m-d', strtotime('-7 days')) . ' 00:00:00', ':EndDate' => date('Y-m-d', strtotime('-1 days')) . ' 23:59:59'));   
            }
            return $result;
        } catch (PDOException $Exception) {
            throw new Exception($Exception->getMessage());
        }
    }
}