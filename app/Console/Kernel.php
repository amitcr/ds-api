<?php
namespace App\Console;

use App\Core\CronKernel;
use App\Core\Schedule;
// use App\Console\Commands\ClearTempUsers;
use App\Console\Commands\SendReminderEmails;
use App\Console\Commands\ValidateCoupons;
use App\Console\Commands\CouponExpiryReminderEmail;
use App\Console\Commands\CouponAutoRecharge;
use App\Console\Commands\ResyncCouponUsageCount;
use App\Console\Commands\MiniUsageReminder;
use App\Console\Commands\UpcomingAutoRechargeReminder;
use App\Console\Commands\AbandonedAssessmentFollowUp;
use App\Console\Commands\GenerateAssessmentReport;
use App\Console\Commands\DeleteDuplicateAssessments;
use App\Console\Commands\PruneReportLinks;
use App\Console\Commands\ReconcileCredits;
use App\Console\Commands\ReleaseCommissions;
use App\Console\Commands\SyncPayPalPayouts;
use App\Console\Commands\BackfillReportFilenames;
use App\Console\Commands\BackfillAssessmentStep;
use App\Console\QueueWorkerCommand;

class Kernel extends CronKernel
{
    protected function schedule(Schedule $schedule)
    {
        // $schedule->command(ClearTempUsers::class)->daily();
        // $schedule->command(SendReminderEmails::class)->everyMinute();
        // $schedule->command(ValidateCoupons::class)->dailyAt('00:00')->timezone('UTC');

        $schedule->command('emails:send-reminders')->dailyAt('16:00')->timezone('UTC');

        // Active Commands
        $schedule->command('emails:coupon-expire-reminder')->dailyAt('16:00')->timezone('UTC');
        $schedule->command('emails:auto-recharge-reminder')->everyMinute();

        $schedule->command('coupons:coupon-auto-recharge')->everyMinute();
        $schedule->command('coupons:expire-status')->dailyAt('06:00')->timezone('UTC');
        // Self-healing recount of the denormalised coupons.usage_count. Runs after
        // expire-status so it corrects anything that pass leaves behind.
        $schedule->command('coupons:resync-usage-count')->dailyAt('06:10')->timezone('UTC');
        // 16:05, not 16:00, to keep it clear of the two reminder emails already at 16:00.
        $schedule->command('emails:mini-usage-reminder')->dailyAt('16:05')->timezone('UTC');

        $schedule->command('assessments:abandoned-followup')->everyMinute();
        $schedule->command('assessments:generate-report')->everyMinute();
        $schedule->command('assessments:delete-duplicates')->dailyAt('06:00')->timezone('UTC');

        // Delete report link rows expired more than ReportLinkService::KEEP_MONTHS ago.
        $schedule->command('reports:prune-links')->dailyAt('06:25')->timezone('UTC');

        // Credit ledger: report balances that differ from their newest ledger entry (changes nothing).
        $schedule->command('credits:reconcile')->dailyAt('06:15')->timezone('UTC');

        // Held affiliate commissions are added to earnings when their hold period ends.
        $schedule->command('commissions:release')->cron('*/15 * * * *');

        // PayPal payouts: settle results the webhook missed (paid, returned, failed).
        $schedule->command('payouts:sync-paypal')->cron('*/15 * * * *');

    }

    protected function commands()
    {
        // $this->register(ClearTempUsers::class);
        $this->register(SendReminderEmails::class);

        // Active Commands
        $this->register(ValidateCoupons::class);
        $this->register(CouponExpiryReminderEmail::class);
        $this->register(CouponAutoRecharge::class);
        $this->register(ResyncCouponUsageCount::class);
        $this->register(MiniUsageReminder::class);
        $this->register(UpcomingAutoRechargeReminder::class);
        $this->register(AbandonedAssessmentFollowUp::class);
        $this->register(GenerateAssessmentReport::class);
        $this->register(DeleteDuplicateAssessments::class);
        $this->register(PruneReportLinks::class);
        $this->register(ReconcileCredits::class);
        $this->register(ReleaseCommissions::class);
        $this->register(SyncPayPalPayouts::class);

        // One-time backfill (manual run only — intentionally not scheduled).
        $this->register(BackfillReportFilenames::class);
        $this->register(BackfillAssessmentStep::class);

        // QueueWorker can be registered here
        $this->register(QueueWorkerCommand::class);
    }
}
