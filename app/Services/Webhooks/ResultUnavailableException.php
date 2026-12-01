<?php
namespace App\Services\Webhooks;

use Exception;

/** The event needs the assessment result, and the scoring engine could not return it (yet). */
class ResultUnavailableException extends Exception
{
}
