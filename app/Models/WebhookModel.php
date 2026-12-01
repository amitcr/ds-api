<?php
namespace App\Models;

use App\Services\Webhooks\WebhookEvents;

/**
 * An affiliate's or company's webhook ({prefix}mytemp_webhooks, owned by Plugin 1).
 */
class WebhookModel extends BaseModel
{
    protected $table = 'mytemp_webhooks'; // NO prefix here!
    protected $primaryKey = 'id';
    public $timestamps = false;

    protected $fillable = [
        'user_id',
        'webhook_title',
        'webhook_description',
        'webhook_url',
        'webhook_status',
        'webhook_events',
        'secret',
        'created_datetime',
        'update_datetime',
    ];

    /** Events this webhook receives. Webhooks saved before events existed get the default. */
    public function events(): array
    {
        $events = json_decode((string) $this->webhook_events, true);
        if (!is_array($events) || empty($events)) {
            return WebhookEvents::DEFAULT_EVENTS;
        }
        return array_values(array_intersect($events, WebhookEvents::ALL));
    }

    public function isActive(): bool
    {
        return $this->webhook_status === 'active';
    }

    /** The signing secret, created and saved on first use for webhooks that have none yet. */
    public function signingSecret(): string
    {
        if (empty($this->secret)) {
            $this->secret = 'whsec_' . bin2hex(random_bytes(24));
            $this->save();
        }
        return (string) $this->secret;
    }
}
