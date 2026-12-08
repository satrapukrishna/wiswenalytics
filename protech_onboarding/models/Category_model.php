<?php
/** Device categories. */
class Category_model
{
    private $db;

    public function __construct(Database $db)
    {
        $this->db = $db;
    }

    public function all($activeOnly = false)
    {
        return $this->db->all(
            'SELECT c.CategoryID, c.CategoryCode, c.CategoryName, c.Description, c.DisplayOrder, c.IsActive,
                    (SELECT COUNT(*) FROM {device_types} t WHERE t.CategoryID = c.CategoryID) AS TypeCount,
                    (SELECT COUNT(*) FROM {devices} d JOIN {device_types} t ON t.DeviceTypeID = d.DeviceTypeID WHERE t.CategoryID = c.CategoryID) AS DeviceCount
               FROM {categories} c' . ($activeOnly ? ' WHERE c.IsActive = 1' : '') . '
              ORDER BY c.DisplayOrder, c.CategoryName'
        );
    }

    public function find($id)
    {
        return $this->db->row('SELECT CategoryID, CategoryCode, CategoryName, Description, DisplayOrder, IsActive FROM {categories} WHERE CategoryID = ?', [(int) $id]);
    }

    /** @return int new id */
    public function create(array $in, $user)
    {
        $data = $this->validate($in);
        $data['CreatedBy'] = (int) $user;
        $this->assertUniqueCode($data['CategoryCode']);
        return $this->db->insert('categories', $data);
    }

    public function update($id, array $in, $user = 0)
    {
        if (!$this->find($id)) {
            throw new InvalidArgumentException('Category not found');
        }
        $data = $this->validate($in);
        $data['UpdatedBy'] = (int) $user;
        $this->assertUniqueCode($data['CategoryCode'], $id);
        $this->db->update('categories', $data, 'CategoryID', (int) $id);
    }

    /**
     * Delete when unused; otherwise refuse (deactivate instead).
     * @return string 'deleted'
     */
    public function delete($id)
    {
        $c = $this->find($id);
        if (!$c) {
            throw new InvalidArgumentException('Category not found');
        }
        $used = (int) $this->db->value('SELECT COUNT(*) FROM {device_types} WHERE CategoryID = ?', [(int) $id]);
        if ($used) {
            throw new DomainException("Category '{$c['CategoryName']}' has $used device type(s). Move or delete them first, or deactivate the category.");
        }
        $this->db->run('DELETE FROM {categories} WHERE CategoryID = ?', [(int) $id]);
        return 'deleted';
    }

    private function validate(array $in)
    {
        $code = strtoupper(trim((string) (isset($in['CategoryCode']) ? $in['CategoryCode'] : '')));
        $name = trim((string) (isset($in['CategoryName']) ? $in['CategoryName'] : ''));
        if (!preg_match('/^[A-Z0-9_]{1,50}$/', $code)) {
            throw new InvalidArgumentException('Code: 1-50 letters, digits or _');
        }
        if ($name === '' || strlen($name) > 255) {
            throw new InvalidArgumentException('Name is required (max 255 characters)');
        }
        return [
            'CategoryCode' => $code,
            'CategoryName' => $name,
            'Description'  => substr(trim((string) (isset($in['Description']) ? $in['Description'] : '')), 0, 1000) ?: null,
            'DisplayOrder' => (int) (isset($in['DisplayOrder']) ? $in['DisplayOrder'] : 0),
            'IsActive'     => !empty($in['IsActive']) ? 1 : 0,
        ];
    }

    private function assertUniqueCode($code, $exceptId = 0)
    {
        if ($this->db->value('SELECT 1 FROM {categories} WHERE CategoryCode = ? AND CategoryID <> ?', [$code, (int) $exceptId])) {
            throw new InvalidArgumentException("Category code '$code' already exists");
        }
    }
}
