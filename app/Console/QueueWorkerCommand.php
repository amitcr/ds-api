<?php
namespace App\Console;

use App\Core\CommandInterface;
use App\Core\Queue;
use App\Core\ChartImagesMissingException;
use App\Core\ReportSourceUnavailableException;
use App\Core\RetryLaterException;
use App\Core\Mail\Mail;
use App\Core\Config;
use App\Core\Logger;

class QueueWorkerCommand implements CommandInterface
{
    public $signature = 'queue:work';
    public $description = 'Process jobs from the queue instantly';

    /** Retry delays (minutes) when a report job's source data could not be read; then it fails. */
    const RETRY_MINUTES = [10, 30, 60, 120, 240];

    public function handle($arguments)
    {
        $queue = new Queue();

        // Infinite loop for background processing
        while (true) {
            $job = $queue->fetchNext();

            if ($job) {
                // $job is a JobModel instance
                $payload = json_decode($job->payload, true);
                $jobClass = $job->job_class;

                try {
                    // Execute the job
                    (new $jobClass())->handle($payload);

                    // Mark job as completed
                    $queue->markCompleted($job);
                    echo "Job {$job->id} completed.\n";
                } catch (RetryLaterException $e) {
                    // The job asked to run again later (e.g. a webhook delivery that failed).
                    $queue->markRetry($job, $e->minutes, $e->payload);
                    echo "Job {$job->id} will retry in {$e->minutes} min: {$e->getMessage()}\n";
                } catch (ChartImagesMissingException $e) {
                    // Not a failure: charts aren't ready. Hold and retry later
                    // (released early when the admin generates the chart).
                    $queue->markHeld($job);
                    echo "Job {$job->id} held: {$e->getMessage()}\n";
                } catch (ReportSourceUnavailableException $e) {
                    // The scoring engine could not be read: retry with a growing delay, then fail.
                    $payload = is_array($payload) ? $payload : [];
                    $retries = (int) ($payload['source_retries'] ?? 0);
                    if ($retries < count(self::RETRY_MINUTES)) {
                        $payload['source_retries'] = $retries + 1;
                        $queue->markRetry($job, self::RETRY_MINUTES[$retries], $payload);
                        Logger::info("Job {$job->id} retry " . ($retries + 1) . ' in ' . self::RETRY_MINUTES[$retries] . ' min: ' . $e->getMessage());
                        echo "Job {$job->id} will retry in " . self::RETRY_MINUTES[$retries] . " min: {$e->getMessage()}\n";
                    } else {
                        $queue->markFailed($job);
                        Logger::error("Job {$job->id} failed after {$retries} retries: " . $e->getMessage());
                        $this->alertAdmin($job, $payload, $e->getMessage(), $retries);
                        echo "Job {$job->id} failed after {$retries} retries: {$e->getMessage()}\n";
                    }
                } catch (\Throwable $e) {
                    // Mark job as failed
                    $queue->markFailed($job);
                    echo "Job {$job->id} failed: {$e->getMessage()}\n";
                }
            } else {
                // No job found, wait 0.5 second before polling again
                usleep(500000);
            }
        }
    }

    /** Emails the site admin (APP_EMAIL on local) when a report job gave up. */
    protected function alertAdmin($job, array $payload, string $reason, int $retries): void
    {
        try {
            $sendTo = Config::get('app.env') == 'local' ? Config::get('app.email') : get_settings_option('admin_email');
            if (!empty($sendTo)) {
                Mail::send($sendTo, 'Report could not be generated', 'report-source-unavailable', [
                    'jobId'        => $job->id,
                    'jobClass'     => $job->job_class,
                    'assessmentId' => $payload['assessment_id'] ?? '',
                    'reason'       => $reason,
                    'retries'      => $retries,
                ]);
            }
        } catch (\Throwable $e) {
            Logger::error('Report failure alert not sent: ' . $e->getMessage());
        }
    }
}
