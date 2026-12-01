<?php
namespace App\Jobs;

use App\Core\Config;
use App\Core\JobInterface;
use App\Core\Logger;
use App\Core\Queue;
use App\Core\RetryLaterException;
use App\Models\AffiliateModel;
use App\Models\AssessmentModel;
use App\Models\AssessmentRelationshipModel;
use App\Models\CompanyModel;
use App\Models\WebhookDeliveryModel;
use App\Models\WebhookModel;
use App\Services\Webhooks\ResultUnavailableException;
use App\Services\Webhooks\WebhookEvents;
use App\Services\Webhooks\WebhookPayloadBuilder;
use Carbon\Carbon;

/**
 * An assessment event happened (queued by Plugin 1's mytemp_dispatch_webhook_event()).
 *
 * Payload: { event, assessment_id, occurred_at, result_retries? }
 *
 * Finds who owns the assessment (the company's user when it came through a company, else the
 * affiliate's), takes their Active webhooks subscribed to the event, builds the body once and
 * queues one SendWebhookJob per webhook. Each (webhook, event, assessment) is sent only once.
 */
class DispatchWebhookEventJob implements JobInterface
{
    public function handle(array $data)
    {
        $event        = (string) ($data['event'] ?? '');
        $assessmentId = (int) ($data['assessment_id'] ?? 0);

        if (!WebhookEvents::isValid($event) || $assessmentId <= 0) {
            Logger::warning('Webhook event ignored: invalid payload', $data);
            return;
        }

        $assessment = AssessmentModel::find($assessmentId);
        if (empty($assessment)) {
            return;
        }

        // Backlog syncs also create affiliate links for old assessments: those are not new.
        if ($event === WebhookEvents::ASSESSMENT_CREATED && !empty($assessment->created_at)) {
            $maxAge = (int) Config::get('webhooks.created_event_max_age_hours', 24);
            if (Carbon::parse($assessment->created_at, 'UTC')->lt(Carbon::now('UTC')->subHours($maxAge))) {
                return;
            }
        }

        $ownerUserId = $this->ownerUserId($assessmentId);
        if (!$ownerUserId) {
            return;
        }

        $webhooks = WebhookModel::where('user_id', $ownerUserId)
            ->where('webhook_status', 'active')
            ->get()
            ->filter(fn (WebhookModel $webhook) => in_array($event, $webhook->events(), true))
            ->filter(fn (WebhookModel $webhook) => !WebhookDeliveryModel::where([
                'webhook_id'    => $webhook->id,
                'event'         => $event,
                'assessment_id' => $assessmentId,
            ])->exists());

        if ($webhooks->isEmpty()) {
            return;
        }

        $eventId    = 'evt_' . bin2hex(random_bytes(12));
        $occurredAt = $this->occurredAt($data['occurred_at'] ?? null);

        try {
            $payload = (new WebhookPayloadBuilder())->build($event, $assessment, $eventId, $occurredAt);
        } catch (ResultUnavailableException $e) {
            $this->retryOrGiveUp($data, $webhooks, $event, $assessmentId, $ownerUserId, $eventId, $e->getMessage());
            return;
        }

        $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $queue = new Queue();

        foreach ($webhooks as $webhook) {
            $delivery = $this->createDelivery($webhook, $ownerUserId, $event, $eventId, $assessmentId, $body, 'pending');
            if ($delivery) {
                $queue->dispatch(SendWebhookJob::class, ['delivery_id' => $delivery->id]);
            }
        }
    }

    /** The WordPress user who owns the assessment's webhooks: the company's user, else the affiliate's. */
    protected function ownerUserId(int $assessmentId): ?int
    {
        $relationship = AssessmentRelationshipModel::where('assessment_id', $assessmentId)->first();
        if (empty($relationship)) {
            return null;
        }

        if (!empty($relationship->company_id)) {
            $company = CompanyModel::find($relationship->company_id);
            return !empty($company->user_id) ? (int) $company->user_id : null;
        }

        if (!empty($relationship->affiliate_id)) {
            $affiliate = AffiliateModel::find($relationship->affiliate_id);
            return !empty($affiliate->user_id) ? (int) $affiliate->user_id : null;
        }

        return null;
    }

    /**
     * The result isn't readable yet: try again later, then record the event as failed on each
     * webhook so it shows in their delivery log.
     */
    protected function retryOrGiveUp(array $data, $webhooks, string $event, int $assessmentId, int $ownerUserId, string $eventId, string $reason): void
    {
        $schedule = (array) Config::get('webhooks.result_retry_minutes', [5, 15, 60, 240]);
        $retries  = (int) ($data['result_retries'] ?? 0);

        if ($retries < count($schedule)) {
            $data['result_retries'] = $retries + 1;
            throw new RetryLaterException($reason, (int) $schedule[$retries], $data);
        }

        Logger::error("Webhook {$event} for assessment {$assessmentId} not sent: {$reason}");
        foreach ($webhooks as $webhook) {
            $delivery = $this->createDelivery($webhook, $ownerUserId, $event, $eventId, $assessmentId, null, 'failed');
            if ($delivery) {
                $delivery->update(['error' => 'The assessment result was not available: ' . $reason]);
            }
        }
    }

    protected function createDelivery(WebhookModel $webhook, int $userId, string $event, string $eventId, int $assessmentId, ?string $body, string $status): ?WebhookDeliveryModel
    {
        try {
            return WebhookDeliveryModel::create([
                'webhook_id'    => $webhook->id,
                'user_id'       => $userId,
                'event'         => $event,
                'event_id'      => $eventId,
                'assessment_id' => $assessmentId,
                'request_body'  => $body,
                'attempts'      => 0,
                'status'        => $status,
                'created_at'    => Carbon::now('UTC')->format('Y-m-d H:i:s'),
            ]);
        } catch (\Illuminate\Database\QueryException $e) {
            // Unique (webhook_id, event, assessment_id): another run already queued it.
            Logger::info("Webhook delivery already exists: webhook {$webhook->id}, {$event}, assessment {$assessmentId}");
            return null;
        }
    }

    protected function occurredAt($value): string
    {
        try {
            if (!empty($value)) {
                return Carbon::parse((string) $value, 'UTC')->utc()->format('Y-m-d\TH:i:s\Z');
            }
        } catch (\Throwable $e) {
            // fall through to now
        }
        return Carbon::now('UTC')->format('Y-m-d\TH:i:s\Z');
    }
}
