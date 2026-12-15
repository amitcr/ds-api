<?php

declare(strict_types=1);

namespace App\Services\Http;

use App\Core\Config;

/**
 * Scoring-engine failure log.
 *
 * Writes failed GraphQL HTTP attempts to logs/graphql-failures-YYYY-MM-DD.log (UTC dates), one
 * readable block per attempt. The first line of a block is the time and the actual error, so
 * failures are easy to scan or grep ("FAILED"); then the details, timings, request headers,
 * query, variables, and the response headers and body.
 *
 * A request counts as failed when it got no reply (timeout, connection error), an HTTP status
 * other than 200, an empty or non-JSON body, a GraphQL `errors` reply, or when it succeeded but
 * took longer than GRAPHQL_REQUEST_LOG_SLOW_MS (default 10000 ms).
 *
 * The log is meant to be shared with the scoring-engine team, so secrets are masked: API keys,
 * Authorization and cookies keep only their last 4 characters, and password / token values are
 * replaced in the query, the variables and the response.
 *
 * Disable with GRAPHQL_REQUEST_LOG=false in .env (config graphql.request_log).
 */
class GraphQLRequestLog
{
    /** Response bodies longer than this are cut (the length is still recorded). */
    private const MAX_BODY_BYTES = 65536;

    /** Field names whose string values are masked in queries, variables and responses. */
    private const SECRET_FIELDS = 'password|accessToken|refreshToken|token|apiKey|api_key|secret|clientSecret';

    /** Header names whose values are masked. */
    private const SECRET_HEADERS = '/(api[-_]?key|authorization|cookie|token|secret)/i';

    /** cURL error numbers that mean "no reply in time". */
    private const TIMEOUT_CURL_CODES = [28];

    private const LOG_DIR = __DIR__ . '/../../../logs/';

    public static function enabled(): bool
    {
        return (bool) Config::get('graphql.request_log', true);
    }

    /** Short random id shared by the attempts of one logical request. */
    public static function newRequestId(): string
    {
        try {
            return bin2hex(random_bytes(6));
        } catch (\Throwable $e) {
            return substr(md5(uniqid('', true)), 0, 12);
        }
    }

    /**
     * Writes one attempt if it failed. Never throws: logging must not break the caller.
     *
     * @param array{
     *     request_id: string, attempt: int, url: string, headers: array<string,string>,
     *     query: string, variables: mixed, started: float,
     *     http_status?: int, response_headers?: array<string,string>, body?: string|false|null,
     *     curl_errno?: int, curl_error?: string, curl_info?: array<string,mixed>
     * } $entry
     */
    public static function write(array $entry): void
    {
        if (!self::enabled()) {
            return;
        }

        try {
            $info    = is_array($entry['curl_info'] ?? null) ? $entry['curl_info'] : [];
            $elapsed = (microtime(true) - (float) ($entry['started'] ?? microtime(true))) * 1000;
            $errno   = (int) ($entry['curl_errno'] ?? 0);
            $status  = (int) ($entry['http_status'] ?? ($info['http_code'] ?? 0));
            $rawBody = ($errno === 0 && is_string($entry['body'] ?? null)) ? $entry['body'] : null;

            $failure = self::classify($errno, (string) ($entry['curl_error'] ?? ''), $status, $rawBody, $elapsed);
            if ($failure === null) {
                return;
            }

            $block = self::format([
                'failure'          => $failure,
                'elapsed'          => $elapsed,
                'source'           => 'ds-api',
                'env'              => (string) Config::get('app.env', ''),
                'request_id'       => (string) ($entry['request_id'] ?? ''),
                'attempt'          => (int) ($entry['attempt'] ?? 1),
                'caller'           => self::caller(),
                'query'            => (string) ($entry['query'] ?? ''),
                'variables'        => $entry['variables'] ?? [],
                'url'              => (string) ($entry['url'] ?? ''),
                'headers'          => (array) ($entry['headers'] ?? []),
                'info'             => $info,
                'status'           => $status,
                'response_headers' => (array) ($entry['response_headers'] ?? []),
                'raw_body'         => $rawBody,
            ]);

            if (!is_dir(self::LOG_DIR)) {
                mkdir(self::LOG_DIR, 0777, true);
            }

            file_put_contents(self::LOG_DIR . 'graphql-failures-' . gmdate('Y-m-d') . '.log', $block, FILE_APPEND | LOCK_EX);
        } catch (\Throwable $e) {
            // Logging is best effort.
        }
    }

    /** Returns the failure line (without the timestamp), or null when the attempt succeeded in time. */
    private static function classify(int $errno, string $curlError, int $status, ?string $rawBody, float $elapsed): ?string
    {
        if ($errno !== 0) {
            $kind = in_array($errno, self::TIMEOUT_CURL_CODES, true) ? 'TIMEOUT / NO REPLY' : 'CONNECTION ERROR';
            return $kind . ' — cURL error ' . $errno . ': ' . $curlError;
        }

        $decoded = ($rawBody !== null && trim($rawBody) !== '') ? json_decode($rawBody) : null;

        if ($status !== 200) {
            $detail = self::graphqlErrorText($decoded);
            return 'HTTP ' . $status . ($detail !== '' ? ' — ' . $detail : '');
        }

        if ($rawBody === null || trim($rawBody) === '') {
            return 'EMPTY RESPONSE — HTTP 200 with no body';
        }

        if (!is_object($decoded)) {
            return 'INVALID RESPONSE — body is not JSON';
        }

        $detail = self::graphqlErrorText($decoded);
        if ($detail !== '') {
            return 'GRAPHQL ERROR — ' . $detail;
        }

        $slowMs = (int) Config::get('graphql.request_log_slow_ms', 10000);
        $slowMs = $slowMs > 0 ? $slowMs : 10000;
        if ($elapsed > $slowMs) {
            return sprintf('SLOW — succeeded but took %d ms (limit %d ms)', (int) $elapsed, $slowMs);
        }

        return null;
    }

    /** "CODE: message" for the first GraphQL error, plus how many more there are. */
    private static function graphqlErrorText(mixed $decoded): string
    {
        if (!is_object($decoded) || empty($decoded->errors) || !is_array($decoded->errors)) {
            return '';
        }

        $first   = $decoded->errors[0];
        $code    = isset($first->extensions->code) ? (string) $first->extensions->code : 'NO_CODE';
        $message = isset($first->message) ? (string) $first->message : '';
        $more    = count($decoded->errors) > 1 ? sprintf(' (+%d more)', count($decoded->errors) - 1) : '';

        return self::redactText($code . ': ' . $message) . $more;
    }

    /** Builds the readable block for one failed attempt. */
    private static function format(array $d): string
    {
        $info  = $d['info'];
        $json  = JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
        $now   = microtime(true);
        $stamp = gmdate('Y-m-d H:i:s', (int) $now) . sprintf('.%03d UTC', (int) (fmod($now, 1) * 1000));

        $timing = [sprintf('total %d ms', (int) $d['elapsed'])];
        if (isset($info['namelookup_time'])) {
            $timing[] = sprintf('dns %d ms', (int) ($info['namelookup_time'] * 1000));
        }
        if (isset($info['connect_time'])) {
            $timing[] = $info['connect_time'] > 0 ? sprintf('connect %d ms', (int) ($info['connect_time'] * 1000)) : 'connect not completed';
        }
        if (isset($info['appconnect_time_us'])) {
            $timing[] = $info['appconnect_time_us'] > 0 ? sprintf('tls %d ms', (int) ($info['appconnect_time_us'] / 1000)) : 'tls not completed';
        }
        if (isset($info['starttransfer_time'])) {
            $timing[] = $d['status'] > 0 ? sprintf('first byte %d ms', (int) ($info['starttransfer_time'] * 1000)) : 'no reply';
        }

        $headers = self::maskHeaders($d['headers']);
        $respH   = self::maskHeaders($d['response_headers']);
        $ray     = $respH['cf-ray'] ?? '';
        $vars    = self::redactValue($d['variables']);

        $lines   = [];
        $lines[] = str_repeat('=', 100);
        $lines[] = '[' . $stamp . '] FAILED  ' . $d['failure'];
        $lines[] = str_repeat('=', 100);
        $lines[] = 'Operation  : ' . self::operation($d['query']);
        $lines[] = 'Caller     : ' . $d['caller'];
        $lines[] = 'Source     : ' . $d['source'] . ($d['env'] !== '' ? ' (env: ' . $d['env'] . ')' : '');
        $lines[] = 'Request ID : ' . $d['request_id'] . '  (attempt ' . $d['attempt'] . ')';
        $lines[] = 'URL        : POST ' . $d['url'];
        $lines[] = 'Timing     : ' . implode(' | ', $timing);
        $lines[] = 'Server IP  : ' . (!empty($info['primary_ip']) ? $info['primary_ip'] : '-') . ($ray !== '' ? '   cf-ray: ' . $ray : '');
        $lines[] = '';
        $lines[] = '--- Request headers ---';
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }
        $lines[] = '';
        $lines[] = '--- Request query ---';
        $lines[] = trim(self::redactText($d['query']));
        $lines[] = '';
        $lines[] = '--- Request variables ---';
        $lines[] = (string) json_encode(empty((array) $vars) ? new \stdClass() : $vars, $json);
        $lines[] = '';

        if ($d['raw_body'] === null) {
            $lines[] = '--- Response ---';
            $lines[] = $d['status'] > 0 ? 'HTTP ' . $d['status'] . ', body not received.' : 'No response received.';
        } else {
            $lines[] = sprintf('--- Response: HTTP %d, %d bytes ---', $d['status'], strlen($d['raw_body']));
            foreach ($respH as $name => $value) {
                $lines[] = $name . ': ' . $value;
            }
            $lines[] = '';
            $lines[] = self::body($d['raw_body'], $json);
        }

        $lines[] = '';

        return implode("\n", $lines) . "\n";
    }

    /** Response body: pretty JSON when it parses and fits, otherwise the (cut) raw text. */
    private static function body(string $raw, int $flags): string
    {
        $bytes = strlen($raw);
        $raw   = self::redactText($raw);

        if ($bytes > self::MAX_BODY_BYTES) {
            return substr($raw, 0, self::MAX_BODY_BYTES) . "\n[... cut at " . self::MAX_BODY_BYTES . " of {$bytes} bytes]";
        }

        $decoded = json_decode($raw);
        if (json_last_error() === JSON_ERROR_NONE && $decoded !== null) {
            $pretty = json_encode($decoded, $flags);
            if ($pretty !== false) {
                return $pretty;
            }
        }

        return $raw === '' ? '(empty body)' : $raw;
    }

    /** Masks string values of secret fields in GraphQL text (`password: "x"`) and JSON (`"password":"x"`). */
    private static function redactText(string $text): string
    {
        $pattern = '/(?<![A-Za-z0-9_])("?)(' . self::SECRET_FIELDS . ')\1(\s*:\s*)"((?:[^"\\\\]|\\\\.)*)"/i';
        $result  = preg_replace($pattern, '$1$2$1$3"[REDACTED]"', $text);

        return $result ?? $text;
    }

    /** Masks secret fields in a variables array/object, recursively. */
    private static function redactValue(mixed $value): mixed
    {
        if (is_object($value)) {
            $value = (array) $value;
        }

        if (!is_array($value)) {
            return $value;
        }

        foreach ($value as $key => $item) {
            if (is_string($key) && preg_match('/^(' . self::SECRET_FIELDS . ')$/i', $key) && is_scalar($item)) {
                $value[$key] = '[REDACTED]';
            } else {
                $value[$key] = self::redactValue($item);
            }
        }

        return $value;
    }

    /** Masks secret header values, keeping the last 4 characters. */
    private static function maskHeaders(array $headers): array
    {
        $out = [];

        foreach ($headers as $name => $value) {
            $value = is_array($value) ? implode(', ', $value) : (string) $value;

            if (preg_match(self::SECRET_HEADERS, (string) $name)) {
                $prefix = '';
                if (preg_match('/^(Bearer|Basic)\s+(.*)$/i', $value, $m)) {
                    $prefix = $m[1] . ' ';
                    $value  = $m[2];
                }
                $value = $value === '' ? '' : $prefix . '****' . (strlen($value) > 8 ? substr($value, -4) : '');
            }

            $out[(string) $name] = $value;
        }

        return $out;
    }

    /** "query getParticipantSession" / "mutation saveSelfAssessmentResponse": the operation type and first root field. */
    private static function operation(string $query): string
    {
        if (preg_match('/^\s*(query|mutation|subscription)?\s*[A-Za-z0-9_]*\s*(?:\([^)]*\))?\s*\{\s*([A-Za-z0-9_]+)/', $query, $m)) {
            return trim(($m[1] !== '' ? $m[1] : 'query') . ' ' . $m[2]);
        }

        return '-';
    }

    /** The api method that made the call, e.g. "App\Services\Api\SelfAssessmentResponseService::save". */
    private static function caller(): string
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 10) as $frame) {
            $class = $frame['class'] ?? '';
            if ($class === '' || $class === self::class || $class === BaseGraphQLService::class || $class === BaseHttpService::class) {
                continue;
            }
            return $class . '::' . ($frame['function'] ?? '');
        }

        return '-';
    }
}