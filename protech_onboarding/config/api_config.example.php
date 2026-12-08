<?php
/**
 * Protech ClientDataService credentials.
 * Copy to api_config.php (git-ignored) and fill in real values.
 */
return [
    'token_url'  => 'https://protechservice.in/ClientDataService/token',
    'data_url'   => 'https://protechservice.in/ClientDataService/api/ConsumptionData',
    'user_id'    => 'CHANGE_ME',   // "UserId" sent in the data request body
    'username'   => 'CHANGE_ME',   // token grant username
    'password'   => 'CHANGE_ME',   // token grant password
    'timeout'    => 90,            // seconds per Protech request
    'verify_ssl' => true,          // set false only if the server CA bundle is broken
];
