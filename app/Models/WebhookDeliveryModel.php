<?php
namespace App\Models;

/**
 * One webhook event sent (or being sent) to one webhook URL
 * ({prefix}mytemp_webhook_deliveries, owned by Plugin 1).
 *
 * status: pending (waiting for its first/next attempt) → delivered | failed.
 * Unique on (webhook_id, event, assessment_id): an event is sent once per assessment.
 */
class WebhookDeliveryModel extends BaseModel
{
    protected $table = 'mytemp_webhook_deliveries'; // NO prefix here!
    protected $primaryKey = 'id';
    public $timestamps = false;

    protected $fillable = [
        'webhook_id',
        'user_id',
        'event',
        'event_id',
        'assessment_id',
        'request_body',
        'response_code',
        'response_body',
        'error',
        'attempts',
        'status',
        'created_at',
        'last_attempt_at',
        'next_attempt_at',
        'delivered_at',
    ];

    public function webhook()
    {
        return $this->belongsTo(WebhookModel::class, 'webhook_id', 'id');
    }
}
