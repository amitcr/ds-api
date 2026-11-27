<?php
namespace App\Core;

use Exception;

/**
 * Thrown by a report job when its source data could not be read (the scoring-engine snapshot
 * failed: engine down, timeout, auth). Not a finished job: the queue worker puts it back with a
 * growing delay and only marks it failed after the last retry (QueueWorkerCommand::RETRY_MINUTES).
 */
class ReportSourceUnavailableException extends Exception
{
}
