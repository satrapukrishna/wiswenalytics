<?php
/** Device types (belong to a category; code is the DeviceCode prefix). */
class Device_type_model
{
    private $db;

    public function __construct(Database $db)
    {
        $this->db = $db;
    }

    public function all($activeOnly = false, $categoryId = null)
    {
        $w = [];
        $p = [];
        if ($activeOnly) {
            $w[] = 't.IsActive = 1 AND c.IsActive = 1';
        }
        if ($categoryId) {
            $w[] = 't.CategoryID = ?';
            $p[] = (int) $categoryId;
        }
        return $this->db->all(
            'SELECT t.DeviceTypeID, t.CategoryID, t.DeviceTypeCode, t.DeviceType, t.DisplayOrder, t.IsActive, c.CategoryName, c.CategoryCode,
                    (SELECT COUNT(*) FROM {devices} d WHERE d.DeviceTypeID = t.DeviceTypeID) AS DeviceCount
               FROM {device_types} t JOIN {categories} c ON c.CategoryID = t.CategoryID' .
            ($w ? ' WHERE ' . implode(' AND ', $w) : '') . '
              ORDER BY c.DisplayOrder, c.CategoryName, t.DisplayOrder, t.DeviceType',
            $p
        );
    }

    public function find($id)
    {
        return $this->db->row('SELECT DeviceTypeID, CategoryID, DeviceTypeCode, DeviceType, DisplayOrder, IsActive FROM {device_types} WHERE DeviceTypeID = ?', [(int) $id]);
    }

    public function create(array $in, $user)
    {
        $data = $this->validate($in);
        $data['CreatedBy'] = (int) $user;
        $this->assertUniqueCode($data['DeviceTypeCode']);
        return $this->db->insert('device_types', $data);
    }

    public function update($id, array $in, $user = 0)
    {
        $t = $this->find($id);
        if (!$t) {
            throw new InvalidArgumentException('Device type not found');
        }
        $data = $this->validate($in);
        $data['UpdatedBy'] = (int) $user;
        $this->assertUniqueCode($data['DeviceTypeCode'], $id);
        $this->db->update('device_types', $data, 'DeviceTypeID', (int) $id);
    }

    private function validate(array $in)
    {
        $code = strtoupper(trim((string) (isset($in['DeviceTypeCode']) ? $in['DeviceTypeCode'] : '')));
        $name = trim((string) (isset($in['DeviceType']) ? $in['DeviceType'] : ''));
        $cat = (int) (isset($in['CategoryID']) ? $in['CategoryID'] : 0);
        if (!preg_match('/^[A-Z0-9]{1,20}$/', $code)) {
            throw new InvalidArgumentException('Code: 1-20 letters or digits (used as device code prefix)');
        }
        if ($name === '' || strlen($name) > 255) {
            throw new InvalidArgumentException('Name is required (max 255 characters)');
        }
        if (!$this->db->value('SELECT 1 FROM {categories} WHERE CategoryID = ?', [$cat])) {
            throw new InvalidArgumentException('Choose a category');
        }
        return [
            'CategoryID'     => $cat,
            'DeviceTypeCode' => $code,
            'DeviceType'     => $name,
            'DisplayOrder'   => (int) (isset($in['DisplayOrder']) ? $in['DisplayOrder'] : 0),
            'IsActive'       => !empty($in['IsActive']) ? 1 : 0,
        ];
    }

    private function assertUniqueCode($code, $exceptId = 0)
    {
        if ($this->db->value('SELECT 1 FROM {device_types} WHERE DeviceTypeCode = ? AND DeviceTypeID <> ?', [$code, (int) $exceptId])) {
            throw new InvalidArgumentException("Device type code '$code' already exists");
        }
    }
}
