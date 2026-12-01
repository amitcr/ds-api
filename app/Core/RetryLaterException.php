<?php
namespace App\Core;

use Exception;

/**
 * Thrown by a job that should run again later instead of failing now.
 *
 * QueueWorkerCommand puts the job back as pending, available after $minutes, with $payload
 * (the job's own state, e.g. an attempt counter) replacing the old payload. The job decides
 * when to stop retrying: on its last attempt it handles the failure itself and returns.
 */
class RetryLaterException extends Exception
{
    public int $minutes;
    public array $payload;

    public function __construct(string $message, int $minutes, array $payload)
    {
        parent::__construct($message);
        $this->minutes = max(1, $minutes);
        $this->payload = $payload;
    }
}
