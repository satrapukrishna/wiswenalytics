<?php
/**
 * Protech ClientDataService client.
 *
 * The bearer token is cached in logs/protech_token_<hash>.json until shortly
 * before it expires; a 401 forces one refresh + retry.
 */
class Protech_api
{
    private $cfg;
    private $tokenFile;
    /** Details of the last fetch() for the API batch log: request (no credentials), http, raw. */
    private $last = [];

    public function __construct(array $cfg)
    {
        $this->cfg = $cfg;
        $this->tokenFile = PO_ROOT . '/logs/protech_token_' . md5($cfg['username'] . '|' . $cfg['token_url']) . '.json';
    }

    /**
     * Fetch all TXN rows for a store code and date.
     * @param string    $storeCode
     * @param DateTime $date
     * @return array list of associative rows as returned by Protech
     */
    public function fetch($storeCode, DateTime $date, $type = 'TXN')
    {
        $body = [
            'StoreCode' => (string) $storeCode,
            'UserId'    => $this->cfg['user_id'],
            'QueryDate' => $date->format('d/m/Y'),
            'Type'      => $type,
        ];
        $this->last = [
            'request' => json_encode(['StoreCode' => $body['StoreCode'], 'QueryDate' => $body['QueryDate'], 'Type' => $type]),
            'http'    => null,
            'raw'     => null,
        ];

        $attempt = 0;
        while (true) {
            $attempt++;
            $token = $this->token($attempt > 1);
            list($status, $raw) = $this->http($this->cfg['data_url'], json_encode($body), [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $token,
            ]);
            $this->last['http'] = $status;
            $this->last['raw'] = $raw;
            if ($status === 401 && $attempt === 1) {
                continue; // token revoked early: refresh once and retry
            }
            if ($status < 200 || $status >= 300) {
                throw new RuntimeException('Protech data API HTTP ' . $status . ': ' . substr((string) $raw, 0, 300));
            }
            break;
        }

        $data = json_decode($raw, true);
        // Some Protech responses are a JSON-encoded string containing JSON.
        if (is_string($data)) {
            $data = json_decode($data, true);
        }
        if ($data === null && trim((string) $raw) !== '' && trim((string) $raw) !== 'null') {
            throw new RuntimeException('Protech data API returned invalid JSON: ' . substr((string) $raw, 0, 300));
        }
        if (!is_array($data)) {
            return [];
        }
        // Accept either a bare list or an object wrapping the list.
        if (!array_key_exists(0, $data) && !empty($data)) {
            foreach (['Data', 'data', 'Result', 'result'] as $k) {
                if (isset($data[$k]) && is_array($data[$k])) {
                    $data = $data[$k];
                    break;
                }
            }
            if (!array_key_exists(0, $data)) {
                $msg = isset($data['Message']) ? $data['Message'] : json_encode($data);
                throw new RuntimeException('Unexpected Protech response: ' . substr($msg, 0, 300));
            }
        }
        return array_values(array_filter($data, 'is_array'));
    }

    /** @return array request / http / raw of the last fetch() (http null when no response arrived) */
    public function lastCall()
    {
        return $this->last + ['request' => null, 'http' => null, 'raw' => null];
    }

    /** Return a valid bearer token, refreshing when expired (or when forced). */
    public function token($forceRefresh = false)
    {
        if (!$forceRefresh && is_file($this->tokenFile)) {
            $cached = json_decode((string) @file_get_contents($this->tokenFile), true);
            if (!empty($cached['token']) && !empty($cached['expires']) && $cached['expires'] > time() + 300) {
                return $cached['token'];
            }
        }

        $form = http_build_query([
            'grant_type' => 'password',
            'username'   => $this->cfg['username'],
            'password'   => $this->cfg['password'],
        ]);
        list($status, $raw) = $this->http($this->cfg['token_url'], $form, ['Content-Type: application/x-www-form-urlencoded']);
        $resp = json_decode((string) $raw, true);
        if ($status < 200 || $status >= 300 || empty($resp['access_token'])) {
            $err = isset($resp['error_description']) ? $resp['error_description'] : substr((string) $raw, 0, 300);
            throw new RuntimeException('Protech token request failed (HTTP ' . $status . '): ' . $err);
        }

        if (!empty($resp['expires_in'])) {
            $expires = time() + (int) $resp['expires_in'];
        } elseif (!empty($resp['.expires']) && strtotime($resp['.expires'])) {
            $expires = strtotime($resp['.expires']);
        } else {
            $expires = time() + 3600;
        }

        $dir = dirname($this->tokenFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        @file_put_contents($this->tokenFile, json_encode(['token' => $resp['access_token'], 'expires' => $expires]), LOCK_EX);
        return $resp['access_token'];
    }

    /**
     * POST with automatic retries for short network glitches (DNS lookup failure,
     * connection refused/reset, TLS handshake failure). Both Protech calls only read
     * data, so repeating them is safe. Slow responses (timeouts) are not retried.
     * @return array [httpStatus, body]
     */
    private function http($url, $body, array $headers)
    {
        $transient = [6, 7, 35, 52, 56]; // couldn't resolve host, couldn't connect, SSL connect error, empty reply, recv failure
        $waits = [2, 5];                  // seconds before the 2nd and 3rd attempt
        for ($attempt = 0; ; $attempt++) {
            try {
                return $this->request($url, $body, $headers);
            } catch (Protech_network_exception $e) {
                if (!in_array($e->getCode(), $transient, true) || !isset($waits[$attempt])) {
                    throw new RuntimeException('Protech request failed: ' . $e->getMessage()
                        . ($attempt ? ' (after ' . ($attempt + 1) . ' attempts)' : ''));
                }
                po_log('Protech retry ' . ($attempt + 1) . ' after: ' . $e->getMessage());
                sleep($waits[$attempt]);
            }
        }
    }

    private function request($url, $body, array $headers)
    {
        $ch = curl_init($url);
        $verify = !isset($this->cfg['verify_ssl']) || $this->cfg['verify_ssl'];
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 20,
            CURLOPT_TIMEOUT        => isset($this->cfg['timeout']) ? (int) $this->cfg['timeout'] : 90,
            CURLOPT_SSL_VERIFYPEER => $verify,
            CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0,
            CURLOPT_ENCODING       => '',
        ]);
        $raw = curl_exec($ch);
        if ($raw === false) {
            $err = curl_error($ch);
            $errno = curl_errno($ch);
            curl_close($ch);
            throw new Protech_network_exception($err, $errno);
        }
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        return [$status, $raw];
    }
}

/** curl-level failure (code = curl errno). Internal to Protech_api. */
class Protech_network_exception extends RuntimeException
{
}
