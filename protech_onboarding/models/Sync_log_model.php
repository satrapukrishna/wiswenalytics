<?php
/**
 * Module run history ({sync_runs}, {cron_runs}), the NIFT API call log ({api_batches},
 * optional {api_payloads}) and error mirroring into NIFT {cronlogs}.
 */
class Sync_log_model
{
    const COUNT_COLS = ['Fetched', 'Matched', 'Inserted', 'Duplicate', 'Unregistered', 'Invalid', 'Failed'];
    const CRONLOG_TASK = 'ProtechSync';

    private $db;
    /** Current cron run, stamped on sync_runs rows written during it. */
    private $cronRunId = null;

    public function __construct(Database $db)
    {
        $this->db = $db;
    }

    // ------------------------------------------------------------ sync_runs

    public function start($type, $storeCode, $queryDate, $triggeredBy)
    {
        return $this->db->insert('sync_runs', [
            'CronRunID'   => $this->cronRunId,
            'RunType'     => $type,
            'StoreCode'   => $storeCode,
            'QueryDate'   => $queryDate,
            'TriggeredBy' => substr((string) $triggeredBy, 0, 100),
            'StartedAt'   => date('Y-m-d H:i:s'),
            'Status'      => 'RUNNING',
        ]);
    }

    public function finish($runId, array $counts, $status, $error = null, $batchId = null)
    {
        $data = [];
        foreach (self::COUNT_COLS as $c) {
            $data[$c] = isset($counts[$c]) ? (int) $counts[$c] : 0;
        }
        $data['Status'] = $status;
        $data['ErrorMessage'] = $error === null ? null : substr($error, 0, 4000);
        $data['FinishedAt'] = date('Y-m-d H:i:s');
        if ($batchId) {
            $data['BatchID'] = (int) $batchId;
        }
        $this->db->update('sync_runs', $data, 'RunID', $runId);
    }

    /** Log an error to the file log and NIFT {cronlogs}; never throws. */
    public function error($task, $message)
    {
        po_log($task . ': ' . $message, 'error');
        try {
            $this->db->insert('cronlogs', [
                'TaskName'     => self::CRONLOG_TASK . ':' . $task,
                'ErrorMessage' => substr((string) $message, 0, 60000),
                'LoggedTime'   => date('Y-m-d H:i:s'),
            ]);
        } catch (Throwable $e) {
            po_log('cronlogs insert failed: ' . $e->getMessage(), 'error');
        }
    }

    /**
     * Filtered run history.
     * @param array $f store, type, status, from (Y-m-d), to (Y-m-d), cron
     */
    public function search(array $f = [], $limit = 100, $offset = 0)
    {
        list($where, $params) = $this->where($f);
        return $this->db->all(
            'SELECT * FROM {sync_runs}' . $where . ' ORDER BY RunID DESC LIMIT ' . (int) $limit . ' OFFSET ' . (int) $offset,
            $params
        );
    }

    public function count(array $f = [])
    {
        list($where, $params) = $this->where($f);
        return (int) $this->db->value('SELECT COUNT(*) FROM {sync_runs}' . $where, $params);
    }

    public function recent($limit = 25)
    {
        return $this->search([], $limit);
    }

    private function where(array $f)
    {
        $w = [];
        $p = [];
        if (!empty($f['store'])) { $w[] = 'StoreCode = ?'; $p[] = $f['store']; }
        if (!empty($f['type'])) { $w[] = 'RunType = ?'; $p[] = $f['type']; }
        if (!empty($f['status'])) { $w[] = 'Status = ?'; $p[] = $f['status']; }
        if (!empty($f['from'])) { $w[] = 'StartedAt >= ?'; $p[] = $f['from'] . ' 00:00:00'; }
        if (!empty($f['to'])) { $w[] = 'StartedAt <= ?'; $p[] = $f['to'] . ' 23:59:59'; }
        if (!empty($f['cron'])) { $w[] = 'CronRunID = ?'; $p[] = (int) $f['cron']; }
        return [$w ? ' WHERE ' . implode(' AND ', $w) : '', $p];
    }

    /** Totals for today's SYNC runs (dashboard). */
    public function todayTotals()
    {
        return $this->db->row(
            "SELECT COUNT(*) AS Runs, COALESCE(SUM(Inserted),0) AS Inserted, COALESCE(SUM(Duplicate),0) AS Duplicate,
                    COALESCE(SUM(Unregistered),0) AS Unregistered, COALESCE(SUM(Invalid),0) AS Invalid, COALESCE(SUM(Failed),0) AS Failed,
                    COALESCE(SUM(Status = 'FAILED'),0) AS FailedRuns, COALESCE(SUM(Status = 'PARTIAL'),0) AS PartialRuns
               FROM {sync_runs} WHERE RunType = 'SYNC' AND StartedAt >= CURDATE()"
        );
    }

    /** Mark runs stuck in RUNNING (killed process) as FAILED after 2 hours. */
    public function reapStale()
    {
        $this->db->run(
            "UPDATE {sync_runs} SET Status = 'FAILED', ErrorMessage = 'Run did not finish (process terminated)', FinishedAt = NOW()
              WHERE Status = 'RUNNING' AND StartedAt < (NOW() - INTERVAL 2 HOUR)"
        );
        $this->db->run(
            "UPDATE {cron_runs} SET Status = 'FAILED', Message = 'Cron did not finish (process terminated)', FinishedAt = NOW()
              WHERE Status = 'RUNNING' AND StartedAt < (NOW() - INTERVAL 2 HOUR)"
        );
    }

    // ------------------------------------------------- NIFT API call log

    /** Open an {api_batches} row for one Protech call. */
    public function batchStart($storeId, $queryDate, $request)
    {
        return $this->db->insert('api_batches', [
            'VendorStoreCodeID' => (int) $storeId,
            'QueryDate'         => $queryDate,
            'RequestPayload'    => $request,
            'ResponseStatus'    => 'RUNNING',
            'StartedDate'       => date('Y-m-d H:i:s'),
        ]);
    }

    public function batchFinish($batchId, $status, $http, $records, $error = null)
    {
        $this->db->update('api_batches', [
            'ResponseStatus'  => $status,
            'HTTPStatusCode'  => $http === null ? null : (int) $http,
            'RecordsReceived' => (int) $records,
            'CompletedDate'   => date('Y-m-d H:i:s'),
            'ErrorMessage'    => $error === null ? null : substr($error, 0, 60000),
        ], 'BatchID', (int) $batchId);
    }

    /** Store the raw Protech JSON of a batch ({api_payloads}); returns RawPayloadID. */
    public function rawPayload($batchId, $storeId, $storeCode, $json)
    {
        return $this->db->insert('api_payloads', [
            'BatchID'           => (int) $batchId,
            'VendorStoreCodeID' => (int) $storeId,
            'StoreCode'         => $storeCode,
            'PayloadJSON'       => (string) $json,
        ]);
    }

    public function recentBatches($limit = 25)
    {
        return $this->db->all(
            'SELECT b.BatchID, b.VendorStoreCodeID, sc.StoreCode, b.QueryDate, b.ResponseStatus, b.HTTPStatusCode, b.RecordsReceived,
                    b.StartedDate, b.CompletedDate, TIMESTAMPDIFF(SECOND, b.StartedDate, b.CompletedDate) AS Seconds, b.ErrorMessage
               FROM {api_batches} b
               LEFT JOIN {stores} sc ON sc.VendorStoreCodeID = b.VendorStoreCodeID
              ORDER BY b.BatchID DESC LIMIT ' . (int) $limit
        );
    }

    /** This module's entries in NIFT {cronlogs}. */
    public function recentCronlogs($limit = 25)
    {
        return $this->db->all(
            'SELECT CronLogID, TaskName, ErrorMessage, LoggedTime FROM {cronlogs}
              WHERE TaskName LIKE ? ORDER BY CronLogID DESC LIMIT ' . (int) $limit,
            [self::CRONLOG_TASK . '%']
        );
    }

    // ------------------------------------------------------------ cron_runs

    public function cronStart($job = 'protech_sync')
    {
        $this->cronRunId = $this->db->insert('cron_runs', [
            'JobName'   => $job,
            'Host'      => substr((string) gethostname(), 0, 100),
            'PID'       => getmypid() ?: null,
            'StartedAt' => date('Y-m-d H:i:s'),
            'Status'    => 'RUNNING',
        ]);
        return $this->cronRunId;
    }

    public function cronFinish($status, $stores, $inserted, $message = null)
    {
        if (!$this->cronRunId) {
            return;
        }
        $this->db->update('cron_runs', [
            'FinishedAt'      => date('Y-m-d H:i:s'),
            'Status'          => $status,
            'StoresProcessed' => (int) $stores,
            'Inserted'        => (int) $inserted,
            'Message'         => $message === null ? null : substr($message, 0, 4000),
        ], 'CronRunID', $this->cronRunId);
        $this->cronRunId = null;
    }

    public function lastCron($job = 'protech_sync')
    {
        return $this->db->row('SELECT * FROM {cron_runs} WHERE JobName = ? ORDER BY CronRunID DESC LIMIT 1', [$job]);
    }

    public function recentCron($limit = 20, $job = null)
    {
        if ($job) {
            return $this->db->all('SELECT * FROM {cron_runs} WHERE JobName = ? ORDER BY CronRunID DESC LIMIT ' . (int) $limit, [$job]);
        }
        return $this->db->all('SELECT * FROM {cron_runs} ORDER BY CronRunID DESC LIMIT ' . (int) $limit);
    }

    /** Last time a successful ROLLUP run covered the given date. */
    public function lastRollupFor($ymd, $storeCode)
    {
        return $this->db->value(
            "SELECT MAX(StartedAt) FROM {sync_runs} WHERE RunType = 'ROLLUP' AND QueryDate = ? AND StoreCode = ? AND Status = 'SUCCESS'",
            [$ymd, $storeCode]
        );
    }
}
