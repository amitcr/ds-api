<?php

declare(strict_types=1);

namespace App\Services\Http;

use App\Core\Config;
use App\Core\Logger;

/**
 * BaseGraphQLService
 *
 * Single GraphQL connection manager for the /api application.
 *
 * WP settings keys (stored under option_name = mytemp_settings):
 *   staging_mode                 → bool   — when true, use staging endpoint
 *   graphql_endpoint_production  → string — production GraphQL endpoint URL
 *   graphql_endpoint_staging     → string — staging GraphQL endpoint URL
 *
 * Credentials are read from .env via config/graphql.php:
 *   GRAPHQL_PROD_APP_ID / GRAPHQL_PROD_API_KEY
 *   GRAPHQL_STAGING_APP_ID / GRAPHQL_STAGING_API_KEY
 *
 * Usage:
 *   $client = new BaseGraphQLService();
 *   $data   = $client->graphql('mutation { ... }', ['var' => 'value']);
 *
 * @since 2.0
 */
class BaseGraphQLService
{
    /**
     * Every documented scoring-engine `extensions.code`, mapped to how the api must react.
     *
     *   validation   — the request is wrong; never retry
     *   auth         — credential problem; never retry, log loudly
     *   domain       — session/phase state; never retry, surface to the caller
     *   locale       — retry once in English; a missing translation must not fail a report
     *   retryable    — transient server fault; one retry is safe
     *   rate_limited — back off for extensions.details.retryAfter, then retry once
     *
     * @var array<string, string>
     */
    private const ERROR_CATEGORIES = [
        'VALIDATION_ERROR'         => 'validation',
        'INVALID_INPUT'            => 'validation',
        'MISSING_REQUIRED_FIELD'   => 'validation',

        'UNAUTHORIZED'             => 'auth',
        'FORBIDDEN'                => 'auth',
        'TENANT_MISMATCH'          => 'auth',

        'SESSION_NOT_FOUND'        => 'domain',
        'EDITION_NOT_FOUND'        => 'domain',
        'SESSION_LIMIT_REACHED'    => 'domain',
        'PHASE_ORDER_ERROR'        => 'domain',
        'INVALID_PHASE_TRANSITION' => 'domain',
        'DUPLICATE_RESPONSE'       => 'domain',
        'INCOMPLETE_PHASE'         => 'domain',

        'UNSUPPORTED_LOCALE'       => 'locale',

        'INTERNAL_ERROR'           => 'retryable',
        'DATABASE_ERROR'           => 'retryable',
        'EXTERNAL_SERVICE_ERROR'   => 'retryable',

        'RATE_LIMITED'             => 'rate_limited',
    ];

    /**
     * Longest we sleep on a RATE_LIMITED hint before the single retry.
     *
     * The queue worker can afford the engine's full suggested back-off; an HTTP request
     * cannot, because the participant's browser is waiting on it.
     */
    private const RATE_LIMIT_MAX_WAIT_CLI  = 30;
    private const RATE_LIMIT_MAX_WAIT_HTTP = 3;

    private string $url;

    /** @var array<string, string> */
    private array $headers;

    /** Human-readable message from the last failed graphql() call. Null on success. */
    private ?string $lastError = null;

    /**
     * Locale sent as the X-Lang header. DS runs assessments in more than one language,
     * so this is set per assessment (from the assessment's `lang` column) rather than
     * being a global default.
     */
    private string $lang = '';

    public function __construct()
    {
        $this->url     = $this->resolveEndpointUrl();
        $this->headers = $this->buildHeaders();
    }

    /**
     * Sets the locale for subsequent requests and rebuilds the header set.
     *
     * Empty or 'en' omits X-Lang — English is the engine's default content, and skipping
     * it avoids UNSUPPORTED_LOCALE if 'en' is not in the configured locale set.
     *
     * @param  string $lang Language code, e.g. 'ja'.
     * @return $this
     */
    public function setLang(string $lang = ''): self
    {
        $this->lang    = strtolower(trim($lang));
        $this->headers = $this->buildHeaders();

        return $this;
    }

    /**
     * Returns the human-readable error message from the last failed graphql() call,
     * or null if the last call succeeded.
     */
    public function getLastError(): ?string
    {
        return $this->lastError;
    }

    /**
     * Sends a GraphQL query or mutation to the configured endpoint.
     *
     * Retries at most once, and only for a failure a retry can fix: RATE_LIMITED (after
     * the engine's suggested back-off), UNSUPPORTED_LOCALE (retried in English), and the
     * transient server faults. Everything else returns immediately.
     *
     * @param  string               $query     Full GraphQL query/mutation string.
     * @param  array<string, mixed> $variables Variables map passed alongside the operation.
     * @return object|null                     Decoded `data` object, or null on any failure
     *                                         (call getLastError() for a safe message).
     */
    public function graphql(string $query, array $variables = []): ?object
    {
        $this->lastError = null;

        if (empty($this->url)) {
            $envKey = (bool) get_settings_option('mytemp_settings.staging_mode')
                ? 'graphql_endpoint_staging'
                : 'graphql_endpoint_production';
            Logger::error("BaseGraphQLService: GraphQL endpoint URL is missing or not HTTPS in WP settings (mytemp_settings.{$envKey}).");
            $this->lastError = 'The scoring service is not configured. Please contact support.';
            return null;
        }

        $payload = json_encode([
            'query'     => $query,
            'variables' => empty($variables) ? (object) [] : $variables,
        ]);

        if ($payload === false) {
            Logger::error('BaseGraphQLService: Failed to JSON-encode GraphQL payload.');
            $this->lastError = 'Unable to process your request. Please try again.';
            return null;
        }

        $dropLang  = false; // set on UNSUPPORTED_LOCALE so the retry goes out in English
        $attempt   = 0;
        $requestId = GraphQLRequestLog::newRequestId();
        $logEntry  = [
            'request_id' => $requestId,
            'url'        => $this->url,
            'query'      => $query,
            'variables'  => empty($variables) ? (object) [] : $variables,
        ];

        do {
            $retry   = false;
            $headers = $this->headers;

            if ($dropLang) {
                unset($headers['X-Lang']);
            }

            $decoded = $this->send($payload, $headers, $logEntry + ['attempt' => $attempt + 1]);

            // Transport or decode failure — send() has already set lastError.
            if ($decoded === null) {
                return null;
            }

            if (!isset($decoded->errors) || !is_array($decoded->errors) || empty($decoded->errors)) {
                return $decoded->data ?? null;
            }

            $error    = $decoded->errors[0];
            $code     = isset($error->extensions->code) ? (string) $error->extensions->code : '';
            $category = self::errorCategory($code);
            $first    = (0 === $attempt);

            if ($first && 'rate_limited' === $category) {
                $wait = $this->retryAfterSeconds($error);
                Logger::error('BaseGraphQLService: rate limited', [
                    'code'       => $code,
                    'retryAfter' => $wait,
                    'action'     => 'sleeping, then retrying once',
                ]);
                if ($wait > 0) {
                    sleep($wait);
                }
                $retry = true;

            } elseif ($first && 'locale' === $category && isset($headers['X-Lang'])) {
                // Degrade to English rather than failing: a missing translation must
                // never cost the participant their result.
                Logger::error('BaseGraphQLService: unsupported locale', [
                    'code'   => $code,
                    'lang'   => $headers['X-Lang'],
                    'action' => 'retrying without X-Lang',
                ]);
                $dropLang = true;
                $retry    = true;

            } elseif ($first && 'retryable' === $category) {
                Logger::error('BaseGraphQLService: transient engine error', [
                    'code'   => $code,
                    'action' => 'retrying once',
                ]);
                $retry = true;

            } else {
                // Terminal: either a category we never retry, or the retry also failed.
                Logger::error('BaseGraphQLService: GraphQL errors', [
                    'code'     => $code,
                    'category' => $category,
                    'errors'   => array_map(fn($e) => $e->message ?? '', $decoded->errors),
                    'query'    => $query,
                ]);
                $this->lastError = self::userMessage($code, $error->message ?? null);
                return null;
            }

            $attempt++;
        } while ($retry && $attempt < 2);

        return null;
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    /**
     * Resolves the active GraphQL endpoint URL.
     * Uses staging URL when staging_mode is enabled in WP settings,
     * otherwise falls back to the production URL. Only HTTPS is accepted, because
     * these requests carry API keys. Returns '' when the URL is blank or not HTTPS.
     */
    private function resolveEndpointUrl(): string
    {
        $isStaging = (bool) get_settings_option('mytemp_settings.staging_mode');

        $url = trim((string) get_settings_option(
            $isStaging ? 'mytemp_settings.graphql_endpoint_staging' : 'mytemp_settings.graphql_endpoint_production'
        ));

        return stripos($url, 'https://') === 0 ? $url : '';
    }

    /**
     * Builds the headers array, decrypting credentials from WP settings.
     *
     * @return array<string, string>
     */
    private function buildHeaders(): array
    {
        $isStaging = (bool) get_settings_option('mytemp_settings.staging_mode');

        $appId  = $isStaging
            ? (string) Config::get('graphql.staging_app_id')
            : (string) Config::get('graphql.prod_app_id');

        $apiKey = $isStaging
            ? (string) Config::get('graphql.staging_api_key')
            : (string) Config::get('graphql.prod_api_key');

        $headers = [
            'Content-Type' => 'application/json',
            'x-app-id'     => $appId,
            'x-api-key'    => $apiKey,
        ];

        if ('' !== $this->lang && 'en' !== $this->lang) {
            $headers['X-Lang'] = $this->lang;
        }

        return $headers;
    }

    /**
     * Performs one HTTP round trip and decodes the body.
     *
     * @param  string                $payload  JSON request body.
     * @param  array<string, string> $headers  Header map for this attempt.
     * @param  array<string, mixed>  $logEntry Request details for GraphQLRequestLog.
     * @return object|null                     Decoded envelope, or null on transport/decode failure.
     */
    private function send(string $payload, array $headers, array $logEntry = []): ?object
    {
        $headerLines = array_map(
            fn(string $k, string $v): string => "{$k}: {$v}",
            array_keys($headers),
            array_values($headers)
        );

        try {
            $ch = curl_init($this->url);

            $responseHeaders = [];

            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $payload,
                CURLOPT_HTTPHEADER     => $headerLines,
                CURLOPT_TIMEOUT        => 30,
                CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$responseHeaders): int {
                    $parts = explode(':', $line, 2);
                    if (count($parts) === 2) {
                        $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                    }
                    return strlen($line);
                },
            ]);

            $started = microtime(true);
            $body    = curl_exec($ch);
            $errno   = curl_errno($ch);
            $error   = curl_error($ch);
            $info    = curl_getinfo($ch);

            GraphQLRequestLog::write($logEntry + [
                'headers'          => $headers,
                'started'          => $started,
                'http_status'      => (int) ($info['http_code'] ?? 0),
                'response_headers' => $responseHeaders,
                'body'             => $body,
                'curl_errno'       => $errno,
                'curl_error'       => $error,
                'curl_info'        => $info,
            ]);

            if ($errno !== 0) {
                Logger::error('BaseGraphQLService: cURL transport error', [
                    'errno' => $errno,
                    'error' => $error,
                    'url'   => $this->url,
                ]);
                $this->lastError = 'Unable to reach the scoring service. Please try again.';
                return null;
            }

            $decoded = json_decode((string) $body);

            if (json_last_error() !== JSON_ERROR_NONE) {
                Logger::error('BaseGraphQLService: JSON decode failed', ['body' => $body]);
                $this->lastError = 'Received an invalid response from the scoring service. Please try again.';
                return null;
            }

            return is_object($decoded) ? $decoded : null;

        } catch (\Exception $e) {
            Logger::error('BaseGraphQLService: exception', ['message' => $e->getMessage()]);
            $this->lastError = 'An unexpected error occurred. Please try again.';
            return null;
        }
    }

    /**
     * Classifies a documented scoring-engine error code.
     *
     * @return string One of the ERROR_CATEGORIES values, or 'unknown'.
     */
    private static function errorCategory(string $code): string
    {
        return self::ERROR_CATEGORIES[strtoupper(trim($code))] ?? 'unknown';
    }

    /**
     * Reads extensions.details.retryAfter (whole seconds) off a RATE_LIMITED error,
     * clamped to what the current execution context can afford to wait.
     */
    private function retryAfterSeconds(object $error): int
    {
        $seconds = isset($error->extensions->details->retryAfter)
            ? (int) $error->extensions->details->retryAfter
            : 0;

        if ($seconds < 0) {
            $seconds = 0;
        }

        $cap = ('cli' === PHP_SAPI)
            ? self::RATE_LIMIT_MAX_WAIT_CLI
            : self::RATE_LIMIT_MAX_WAIT_HTTP;

        return min($seconds, $cap);
    }

    /**
     * Maps a documented error code to a message safe to show a participant.
     *
     * The engine's own messages are written for developers, so mapped codes are
     * replaced. Unmapped codes (validation) keep the engine's message, which is the
     * actionable one there.
     */
    private static function userMessage(string $code, ?string $engineMessage): string
    {
        switch (strtoupper(trim($code))) {
            case 'RATE_LIMITED':
                return 'The scoring service is busy right now. Please wait a moment and try again.';

            case 'PHASE_ORDER_ERROR':
            case 'INVALID_PHASE_TRANSITION':
            case 'INCOMPLETE_PHASE':
                return 'This step of the assessment is no longer available. Please refresh the page to continue where you left off.';

            case 'SESSION_NOT_FOUND':
            case 'SESSION_LIMIT_REACHED':
                return 'We could not find your assessment session. Please refresh the page or start the assessment again.';

            case 'DUPLICATE_RESPONSE':
                return 'This answer has already been saved.';

            case 'UNAUTHORIZED':
            case 'FORBIDDEN':
            case 'TENANT_MISMATCH':
            case 'EDITION_NOT_FOUND':
            case 'INTERNAL_ERROR':
            case 'DATABASE_ERROR':
            case 'EXTERNAL_SERVICE_ERROR':
                // Configuration or server-side faults — never leak the engine's wording.
                return 'The scoring service is temporarily unavailable. Please try again shortly.';
        }

        return ($engineMessage !== null && '' !== trim($engineMessage))
            ? $engineMessage
            : 'Your response could not be saved. Please try again.';
    }
}
