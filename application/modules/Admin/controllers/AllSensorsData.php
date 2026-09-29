<?php
defined('BASEPATH') OR exit('No direct script access allowed');

date_default_timezone_set('Asia/Calcutta');

class AllSensorsData extends MX_Controller
{
    public function __construct()
    {
        parent::__construct();
        $this->load->model('Push_Report_data_db_table_model');
    }

    function push_water_level_data()
    {
        $this->Push_Report_data_db_table_model->addWaterLevel();
    }

    function push_water_level_graph_data_mumbai()
    {
        $yesterDay = $this->yesterday();
        $this->Push_Report_data_db_table_model->get_hardwares_device_data_waterlevel_report_oberoi(2021000076, $yesterDay, $yesterDay);
    }

    function water_module_data()
    {
        $hardwares = $this->get_hardwares_by_device_name(5, 6);

        $this->run_hardware_reports($hardwares, 'Borewells', 'get_hardwares_device_data_borewell_report');
        $this->run_hardware_reports($hardwares, 'Water Level', 'get_hardwares_device_data_waterlevelmeter_report');
        $this->run_hardware_reports($hardwares, 'Firepump', 'get_hardwares_device_data_firepump_report');
        $this->run_hardware_reports($hardwares, 'Hydro Pnematic System', 'get_hardwares_device_data_hydro_report');
        $this->run_hardware_reports($hardwares, 'Water Meter', 'get_hardwares_device_data_flowmeter_report');
        $this->run_hardware_reports($hardwares, 'DG', 'get_hardwares_device_data_dg_report');
        $this->run_energy_reports($hardwares);
    }

    function push_vegas_cons_data1()
    {
        $this->Push_Report_data_db_table_model->addVegasCons();
    }

    function push_unicef_cons_hourly_data()
    {
        $this->run_single_station_report('get_hardwares_device_data_energymeter_report_unicef_hourly', 2024000527);
    }

    function push_terotam_cons_hourly_data()
    {
        $this->run_single_station_report('get_hardwares_device_data_energymeter_report_terotam_hourly', 2025000133);
    }

    function push_terotam_cons_data()
    {
        $this->run_station_report_group(2025000133, array(
            'get_hardwares_device_data_energymeter_report_terotam',
            'get_hardwares_device_data_energymeter_current_report_terotam'
        ));
    }

    function push_undp_cons_data_single()
    {
        $this->run_single_station_report('get_hardwares_device_data_energymeter_report_undp_single', 66);
    }

    function push_unicef_cons_data()
    {
        $this->run_station_report_group(2024000527, array(
            'get_hardwares_device_data_flowmeter_report_unicef',
            'get_hardwares_device_data_energymeter_report_unicef',
            'get_hardwares_device_data_energymeter_current_report_unicef',
            'get_hardwares_device_data_energymeter_voltage_report_unicef',
            'get_hardwares_device_data_power_factor_report_unicef'
        ));
    }

    function push_undp_cons_hourly_data()
    {
        $this->run_single_station_report('get_hardwares_device_data_energymeter_report_undp_hourly', 66);
    }

    function push_undp_cons_data()
    {
        $this->run_station_report_group(66, array(
            'get_hardwares_device_data_energymeter_report_undp',
            'get_hardwares_device_data_energymeter_current_report_undp',
            'get_hardwares_device_data_energymeter_voltage_report_undp',
            'get_hardwares_device_data_power_factor_report_undp'
        ));
    }

    private function yesterday()
    {
        return date('Y-m-d', strtotime('-1 days'));
    }

    private function get_hardwares_by_device_name($categoryId, $secondCategoryId = null)
    {
        $deviceData = $secondCategoryId === null
            ? $this->Push_Report_data_db_table_model->get_devices_list($categoryId)
            : $this->Push_Report_data_db_table_model->get_devices_list_all($categoryId, $secondCategoryId);

        $hardwares = array();

        foreach ($deviceData as $device) {
            $deviceName = $this->Push_Report_data_db_table_model->get_device_name($device['hardware_device']);

            if (empty($deviceName[0]->device_name)) {
                continue;
            }

            $hardwares[$deviceName[0]->device_name]['hardaware_list'] =
                $this->Push_Report_data_db_table_model->get_hardwares_device_list1($device['hardware_device']);
        }

        return $hardwares;
    }

    private function run_hardware_reports($hardwares, $hardwareName, $method)
    {
        if (empty($hardwares[$hardwareName]['hardaware_list'])) {
            return;
        }

        foreach ($hardwares[$hardwareName]['hardaware_list'] as $hardware) {
            $this->Push_Report_data_db_table_model->{$method}($hardware);
        }
    }

    private function run_energy_reports($hardwares)
    {
        if (empty($hardwares['Energy Meter']['hardaware_list'][0])) {
            return;
        }

        $energyMeter = $hardwares['Energy Meter']['hardaware_list'][0];

        foreach (array(
            'get_hardwares_device_data_energymeter_report',
            'get_hardwares_device_data_energymeter_current_report',
            'get_hardwares_device_data_energymeter_voltage_report',
            'get_hardwares_device_data_power_factor_report'
        ) as $method) {
            $this->Push_Report_data_db_table_model->{$method}($energyMeter);
        }
    }

    private function run_single_station_report($method, $stationId)
    {
        $yesterDay = $this->yesterday();
        $this->Push_Report_data_db_table_model->{$method}($stationId, $yesterDay, $yesterDay);
    }

    private function run_station_report_group($stationId, $methods)
    {
        $yesterDay = $this->yesterday();

        foreach ($methods as $method) {
            $this->Push_Report_data_db_table_model->{$method}($stationId, $yesterDay, $yesterDay);
        }
    }
}