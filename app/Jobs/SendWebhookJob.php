<?php
namespace App\Jobs;

use App\Core\Config;
use App\Core\JobInterface;
use App\Core\Logger;
use App\Core\RetryLaterException;
use App\Models\WebhookDeliveryModel;
use App\Models\WebhookModel;
use App\Services\Webhooks\WebhookSender;
use Carbon\Carbon;

/**
 * Sends one webhook delivery (payload: { delivery_id }).
 *
 * A 2xx answer marks it delivered. Anything else is retried after
 * config('webhooks.retry_minutes') — 1, 10, 60 and 360 minutes — then marked failed.
 * Every retry sends the same body and event id.
 */
class SendWebhookJob implements JobInterface
{
    public function handle(array $data)
    {
        $delivery = WebhookDeliveryModel::find((int) ($data['delivery_id'] ?? 0));
        if (empty($delivery) || $delivery->status !== 'pending') {
            return;
        }

        $now = Carbon::now('UTC')->format('Y-m-d H:i:s');
        $webhook = WebhookModel::find($delivery->webhook_id);

        if (empty($webhook) || !$webhook->isActive()) {
            $delivery->update([
                'status' => 'failed',
                'error'  => empty($webhook) ? 'The webhook was deleted.' : 'The webhook was set to Inactive.',
                'last_attempt_at' => $now,
            ]);
            return;
        }

        $result = (new WebhookSender())->send(
            (string) $webhook->webhook_url,
            (string) $delivery->request_body,
            $webhook->signingSecret(),
            (string) $delivery->event_id,
            (string) $delivery->event
        );

        $attempts = (int) $delivery->attempts + 1;
        $update = [
            'attempts'        => $attempts,
            'last_attempt_at' => $now,
            'response_code'   => $result['code'],
            'response_body'   => $result['body'],
            'error'           => $result['error'],
        ];

        if ($result['ok']) {
            $delivery->update($update + ['status' => 'delivered', 'delivered_at' => $now, 'next_attempt_at' => null]);
            return;
        }

        $schedule = (array) Config::get('webhooks.retry_minutes', [1, 10, 60, 360]);
        $reason = $result['error'] ?: ('HTTP ' . ($result['code'] ?? 'no response'));

        if ($attempts <= count($schedule)) {
            $minutes = (int) $schedule[$attempts - 1];
            $delivery->update($update + [
                'next_attempt_at' => Carbon::now('UTC')->addMinutes($minutes)->format('Y-m-d H:i:s'),
            ]);
            throw new RetryLaterException("Webhook delivery {$delivery->id} failed ({$reason})", $minutes, $data);
        }

        $delivery->update($update + ['status' => 'failed', 'next_attempt_at' => null]);
        Logger::warning("Webhook delivery {$delivery->id} failed after {$attempts} attempts: {$reason}");
    }
}
