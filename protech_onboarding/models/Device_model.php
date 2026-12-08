<?php
/** Onboarded devices and their meters (NIFT {devices} / {meters}). */
class Device_model
{
    private $db;

    public function __construct(Database $db)
    {
        $this->db = $db;
    }

    private function select()
    {
        return 'SELECT d.DeviceID, d.VendorStoreCodeID AS StoreCodeID, d.DeviceTypeID, d.DeviceCode, d.DeviceName, d.IsActive,
                       d.CreatedBy, d.CreatedDate, sc.StoreCode, t.DeviceType, t.DeviceTypeCode, t.CategoryID, c.CategoryName
                  FROM {devices} d
                  JOIN {stores} sc ON sc.VendorStoreCodeID = d.VendorStoreCodeID
                  LEFT JOIN {device_types} t ON t.DeviceTypeID = d.DeviceTypeID
                  LEFT JOIN {categories} c ON c.CategoryID = t.CategoryID';
    }

    /**
     * Device list with counts.
     * @param array $f store (StoreCodeID), category, type, status ('active'|'inactive'), q (search)
     */
    public function search(array $f = [])
    {
        $w = [];
        $p = [];
        if (!empty($f['store'])) { $w[] = 'd.VendorStoreCodeID = ?'; $p[] = (int) $f['store']; }
        if (!empty($f['category'])) { $w[] = 't.CategoryID = ?'; $p[] = (int) $f['category']; }
        if (!empty($f['type'])) { $w[] = 'd.DeviceTypeID = ?'; $p[] = (int) $f['type']; }
        if (isset($f['status']) && $f['status'] === 'active') { $w[] = 'd.IsActive = 1'; }
        if (isset($f['status']) && $f['status'] === 'inactive') { $w[] = 'd.IsActive = 0'; }
        if (!empty($f['q'])) {
            $w[] = '(d.DeviceName LIKE ? OR d.DeviceCode LIKE ?)';
            $p[] = '%' . $f['q'] . '%';
            $p[] = '%' . $f['q'] . '%';
        }
        $rows = $this->db->all($this->select() . ($w ? ' WHERE ' . implode(' AND ', $w) : '') . ' ORDER BY sc.StoreCode, d.DeviceName', $p);
        if (!$rows) {
            return [];
        }
        // Counts in one grouped query each (fast on large NIFT tenants)
        $ids = Database::intList(array_column($rows, 'DeviceID'));
        $meters = [];
        foreach ($this->db->all("SELECT DeviceID, COUNT(*) n FROM {meters} WHERE DeviceID IN ($ids) GROUP BY DeviceID") as $r) {
            $meters[$r['DeviceID']] = (int) $r['n'];
        }
        $sensors = [];
        foreach ($this->db->all("SELECT DeviceID, SUM(COALESCE(IsActive, 1) = 1) n, MAX(LastTxnDate) last FROM {sensors} WHERE DeviceID IN ($ids) GROUP BY DeviceID") as $r) {
            $sensors[$r['DeviceID']] = $r;
        }
        foreach ($rows as &$r) {
            $id = $r['DeviceID'];
            $r['MeterCount'] = isset($meters[$id]) ? $meters[$id] : 0;
            $r['SensorCount'] = isset($sensors[$id]) ? (int) $sensors[$id]['n'] : 0;
            $r['LastReadingAt'] = isset($sensors[$id]) ? $sensors[$id]['last'] : null;
        }
        unset($r);
        return $rows;
    }

    public function find($id)
    {
        return $this->db->row($this->select() . ' WHERE d.DeviceID = ?', [(int) $id]);
    }

    public function meters($deviceId)
    {
        return $this->db->all(
            'SELECT DeviceMeterDetailID AS MeterID, DeviceID, StationId, StationName, UtilityName, UtilityID, LocationName, LocationGroup,
                    MeterName, MeterSerial, MeterType, OnboardingLineName, IsActive
               FROM {meters} WHERE DeviceID = ? ORDER BY MeterSerial, OnboardingLineName',
            [(int) $deviceId]
        );
    }

    /** Edit name / type and active flag. Deactivating also stops syncing its sensors. */
    public function update($id, array $in, $user = 0)
    {
        $d = $this->find($id);
        if (!$d) {
            throw new InvalidArgumentException('Device not found');
        }
        $data = [];
        if (isset($in['DeviceName'])) {
            $name = trim((string) $in['DeviceName']);
            if ($name === '') {
                throw new InvalidArgumentException('Device name is required');
            }
            $data['DeviceName'] = substr($name, 0, 255);
        }
        if (isset($in['DeviceTypeID'])) {
            if (!$this->db->value('SELECT 1 FROM {device_types} WHERE DeviceTypeID = ?', [(int) $in['DeviceTypeID']])) {
                throw new InvalidArgumentException('Unknown device type');
            }
            $data['DeviceTypeID'] = (int) $in['DeviceTypeID'];
        }
        if (array_key_exists('IsActive', $in)) {
            $data['IsActive'] = $in['IsActive'] ? 1 : 0;
        }
        if (!$data) {
            return $d;
        }
        $data['UpdatedBy'] = (int) $user;
        $this->db->transaction(function (Database $db) use ($id, $data) {
            $db->update('devices', $data, 'DeviceID', (int) $id);
            if (array_key_exists('IsActive', $data)) {
                $db->run('UPDATE {meters} SET IsActive = ? WHERE DeviceID = ?', [$data['IsActive'], (int) $id]);
            }
        });
        return $this->find($id);
    }
}
