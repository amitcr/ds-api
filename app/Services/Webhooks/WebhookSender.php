<?php
namespace App\Services\Webhooks;

use App\Core\Config;

/**
 * Sends one signed webhook request.
 *
 * Headers on every request:
 *   Content-Type: application/json
 *   X-Webhook-Id:        the event id (same on retries; receivers can skip duplicates)
 *   X-Webhook-Event:     the event name
 *   X-Webhook-Timestamp: Unix time of this attempt
 *   X-Webhook-Signature: t=<timestamp>,v1=<hex HMAC-SHA256 of "<timestamp>.<body>" with the webhook's secret>
 *
 * Redirects are not followed, and the connection goes to the IP WebhookUrlGuard checked.
 */
class WebhookSender
{
    protected WebhookUrlGuard $guard;

    public function __construct(?WebhookUrlGuard $guard = null)
    {
        $this->guard = $guard ?? new WebhookUrlGuard();
    }

    public static function signature(string $secret, int $timestamp, string $body): string
    {
        return 't=' . $timestamp . ',v1=' . hash_hmac('sha256', $timestamp . '.' . $body, $secret);
    }

    /**
     * @return array{ok:bool, code:?int, body:?string, error:?string}
     */
    public function send(string $url, string $body, string $secret, string $eventId, string $event): array
    {
        try {
            $target = $this->guard->resolve($url);
        } catch (\InvalidArgumentException $e) {
            return ['ok' => false, 'code' => null, 'body' => null, 'error' => 'URL refused: ' . $e->getMessage()];
        }

        $timestamp = time();
        $headers = [
            'Content-Type: application/json',
            'User-Agent: DiscStrengths-Webhooks/1.0',
            'X-Webhook-Id: ' . $eventId,
            'X-Webhook-Event: ' . $event,
            'X-Webhook-Timestamp: ' . $timestamp,
            'X-Webhook-Signature: ' . self::signature($secret, $timestamp, $body),
        ];

        $ip = str_contains($target['ip'], ':') ? '[' . $target['ip'] . ']' : $target['ip'];

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => $url,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_RESOLVE        => [$target['host'] . ':' . $target['port'] . ':' . $ip],
            CURLOPT_CONNECTTIMEOUT => (int) Config::get('webhooks.connect_timeout', 3),
            CURLOPT_TIMEOUT        => (int) Config::get('webhooks.timeout', 5),
        ]);

        $responseBody = curl_exec($ch);
        $error = $responseBody === false ? curl_error($ch) : null;
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);

        return [
            'ok'    => $error === null && $code >= 200 && $code < 300,
            'code'  => $code > 0 ? $code : null,
            'body'  => is_string($responseBody) ? mb_substr($responseBody, 0, 1000) : null,
            'error' => $error,
        ];
    }
}
