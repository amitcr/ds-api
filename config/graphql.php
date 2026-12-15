<?php

/**
 * GraphQL configuration.
 *
 * Enabled flag and endpoint URLs are read from WP settings (wp_options).
 * Credentials are read from .env.
 *
 * .env keys:
 *   GRAPHQL_PROD_APP_ID      — production X-App-Id
 *   GRAPHQL_PROD_API_KEY     — production X-Api-Key
 *   GRAPHQL_STAGING_APP_ID   — staging X-App-Id
 *   GRAPHQL_STAGING_API_KEY  — staging X-Api-Key
 *   GRAPHQL_REQUEST_LOG         — false/0/off/no turns off the failure log (logs/graphql-failures-*.log); on by default
 *   GRAPHQL_REQUEST_LOG_SLOW_MS — a successful request slower than this is logged as SLOW (default 10000)
 */
$requestLog = getenv('GRAPHQL_REQUEST_LOG');

return [
    'request_log'     => $requestLog === false || trim((string) $requestLog) === ''
        ? true
        : !in_array(strtolower(trim((string) $requestLog)), ['0', 'false', 'off', 'no'], true),
    'request_log_slow_ms' => (int) (getenv('GRAPHQL_REQUEST_LOG_SLOW_MS') ?: 10000),
    'prod_app_id'     => getenv('GRAPHQL_PROD_APP_ID')     ?: '',
    'prod_api_key'    => getenv('GRAPHQL_PROD_API_KEY')    ?: '',
    'staging_app_id'  => getenv('GRAPHQL_STAGING_APP_ID')  ?: '',
    'staging_api_key' => getenv('GRAPHQL_STAGING_API_KEY') ?: '',
];
