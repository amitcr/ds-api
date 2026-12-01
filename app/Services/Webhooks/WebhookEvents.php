<?php
namespace App\Services\Webhooks;

/**
 * The webhook events and the data sections each one carries.
 *
 * Plugin 1 keeps the same list for the affiliate's event checkboxes
 * (mytemp_webhook_event_options()); keep them in sync.
 */
final class WebhookEvents
{
    public const ASSESSMENT_CREATED         = 'assessment.created';
    public const ASSESSMENT_SELF_COMPLETED  = 'assessment.self_completed';
    public const ASSESSMENT_NEEDS_COMPLETED = 'assessment.needs_completed';
    public const ASSESSMENT_FINISHED        = 'assessment.finished';

    public const ALL = [
        self::ASSESSMENT_CREATED,
        self::ASSESSMENT_SELF_COMPLETED,
        self::ASSESSMENT_NEEDS_COMPLETED,
        self::ASSESSMENT_FINISHED,
    ];

    /** What a webhook receives when it has no saved selection (webhooks made before events existed). */
    public const DEFAULT_EVENTS = [self::ASSESSMENT_NEEDS_COMPLETED];

    /** Payload version, sent as `version` in every body. */
    public const VERSION = 1;

    /**
     * Sections of `data` per event. A new section (e.g. code, payment) is a builder method
     * in WebhookPayloadBuilder plus its name here on the events that carry it.
     */
    public const SECTIONS = [
        self::ASSESSMENT_CREATED         => ['assessment', 'participant'],
        self::ASSESSMENT_SELF_COMPLETED  => ['assessment', 'participant'],
        self::ASSESSMENT_NEEDS_COMPLETED => ['assessment', 'participant', 'result'],
        self::ASSESSMENT_FINISHED        => ['assessment', 'participant', 'result'],
    ];

    public static function isValid(string $event): bool
    {
        return in_array($event, self::ALL, true);
    }

    public static function sections(string $event): array
    {
        return self::SECTIONS[$event] ?? [];
    }
}
