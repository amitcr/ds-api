<?php
// config/webhooks.php — outgoing affiliate/company webhooks.
return [
    // Seconds to wait for the receiver (connect + response).
    'timeout' => (int) (getenv('WEBHOOK_TIMEOUT') ?: 5),
    'connect_timeout' => (int) (getenv('WEBHOOK_CONNECT_TIMEOUT') ?: 3),
    // Minutes between delivery attempts after a failure; one attempt per entry, plus the first.
    'retry_minutes' => [1, 10, 60, 360],
    // Minutes between tries when the assessment result can't be read from the scoring engine yet.
    'result_retry_minutes' => [5, 15, 60, 240],
    // Ports a webhook URL may use.
    'allowed_ports' => [80, 443, 8080, 8443],
    // `assessment.created` is skipped for assessments created longer ago than this (backlog syncs).
    'created_event_max_age_hours' => 24,
];
