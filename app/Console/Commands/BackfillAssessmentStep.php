<?php
namespace App\Console\Commands;

use App\Core\CommandInterface;
use App\Core\Logger;
use App\Models\AssessmentModel;
use App\Models\AssessmentRelationshipModel;
use App\Models\CouponModel;
use App\Models\CouponTrackingModel;
use App\Models\ParticipantModel;
use App\Models\UserMetaModel;
use Illuminate\Database\Capsule\Manager as DB;

/**
 * One-time: fill the funnel step and the referral chain affiliate on rows created before those
 * columns existed.
 *
 * 1. mytemp_assessments.assessment_step, from the statuses:
 *      assessment finished                          → completed
 *      both surveys completed, a mini-report code   → mini
 *      both surveys completed, otherwise            → payment
 *      self completed, needs survey started         → needs
 *      anything else                                → self (unchanged)
 *    Only rows still at the default 'self' (or NULL) are touched, so steps the plugin has
 *    written since the upgrade are never overwritten.
 *
 * 2. affcp_assessment_relationship.parent_affiliate_id, from the participant user's
 *    _parent_affiliate_id user meta. Only rows where it is still NULL are touched.
 *
 * Dry run by default (prints the counts). With apply=1 every change is written to
 * logs/assessment-step-backfill-{time}.csv (table, row id, old value, new value). Safe to run again.
 *
 *   php artisan assessments:backfill-step            dry run
 *   php artisan assessments:backfill-step apply=1    write the changes
 */
class BackfillAssessmentStep implements CommandInterface
{
    public $signature = 'assessments:backfill-step';
    public $description = 'One-time: set assessment_step and parent_affiliate_id on older rows (dry run unless apply=1).';

    public function handle($arguments)
    {
        // Options come as key=value ("--key=value" works too).
        $opts = [];
        foreach ((array) $arguments as $k => $v) {
            $opts[ltrim((string) $k, '-')] = $v;
        }
        $apply = ($opts['apply'] ?? '') === '1';

        $mode = $apply ? 'APPLY' : 'DRY RUN';
        $this->out("assessments:backfill-step ({$mode})");
        Logger::info("assessments:backfill-step started ({$mode})");

        $prefix        = DB::connection()->getTablePrefix();
        $assessments   = $prefix . (new AssessmentModel)->getTable();
        $relationships = $prefix . (new AssessmentRelationshipModel)->getTable();
        $tracking      = $prefix . (new CouponTrackingModel)->getTable();
        $coupons       = $prefix . (new CouponModel)->getTable();
        $participants  = $prefix . (new ParticipantModel)->getTable();
        $usermeta      = $prefix . (new UserMetaModel)->getTable();

        $stepExpr = "CASE
            WHEN a.assessment_status = 'finished' THEN 'completed'
            WHEN a.assessment_status = 'completed' AND a.needs_assessment_status = 'completed' THEN
                IF(EXISTS(SELECT 1 FROM `{$tracking}` t
                          JOIN `{$coupons}` c ON c.coupon_id = t.coupon_id
                          WHERE t.assessment_id = a.assessment_id
                            AND t.usage_status IN ('pending','assigned','completed')
                            AND c.mini_report = 1), 'mini', 'payment')
            WHEN a.assessment_status = 'completed' AND a.needs_assessment_status <> '' THEN 'needs'
            ELSE 'self' END";

        $steps = DB::select(
            "SELECT a.assessment_id AS id, a.assessment_step AS old_value, {$stepExpr} AS new_value
             FROM `{$assessments}` a
             WHERE (a.assessment_step = 'self' OR a.assessment_step IS NULL)
             HAVING new_value <> 'self'
             ORDER BY a.assessment_id"
        );

        $parents = DB::select(
            "SELECT r.id AS id, r.parent_affiliate_id AS old_value, CAST(m.meta_value AS UNSIGNED) AS new_value
             FROM `{$relationships}` r
             JOIN `{$participants}` p ON p.participant_id = r.participant_id
             JOIN `{$usermeta}` m ON m.user_id = p.user_id AND m.meta_key = '_parent_affiliate_id'
             WHERE r.parent_affiliate_id IS NULL AND m.meta_value REGEXP '^[0-9]+$' AND m.meta_value <> '0'
             ORDER BY r.id"
        );

        $byStep = [];
        foreach ($steps as $row) {
            $byStep[$row->new_value] = ($byStep[$row->new_value] ?? 0) + 1;
        }
        ksort($byStep);
        $stepSummary = $byStep
            ? implode(', ', array_map(fn($step, $n) => "{$step} {$n}", array_keys($byStep), $byStep))
            : 'none';
        $this->out('assessment_step to set: ' . count($steps) . " ({$stepSummary}).");
        $this->out('parent_affiliate_id to set: ' . count($parents) . '.');

        if (!$apply) {
            $this->out('Dry run: nothing changed. Run again with apply=1 to write these values.');
            Logger::info("assessments:backfill-step DRY RUN done. Steps: " . count($steps) . " ({$stepSummary}); parents: " . count($parents) . '.');
            return true;
        }

        $logDir = PROJECT_ROOT . '/api/logs';
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0775, true);
        }
        $csvPath = $logDir . '/assessment-step-backfill-' . date('Ymd-His') . '.csv';
        $csv     = fopen($csvPath, 'w');
        fputcsv($csv, ['table', 'id', 'old_value', 'new_value', 'result'], ',', '"', '');
        $this->out("Change log: {$csvPath}");

        $stepsDone = 0;
        foreach ($steps as $row) {
            // Re-checked in the WHERE, so a step written by the plugin meanwhile is kept.
            $changed = DB::update(
                "UPDATE `{$assessments}` SET assessment_step = ?
                 WHERE assessment_id = ? AND (assessment_step = 'self' OR assessment_step IS NULL)",
                [$row->new_value, $row->id]
            );
            $stepsDone += $changed;
            fputcsv($csv, ['mytemp_assessments', $row->id, $row->old_value ?? 'NULL', $row->new_value, $changed ? 'updated' : 'skipped'], ',', '"', '');
        }

        $parentsDone = 0;
        foreach ($parents as $row) {
            $changed = DB::update(
                "UPDATE `{$relationships}` SET parent_affiliate_id = ? WHERE id = ? AND parent_affiliate_id IS NULL",
                [$row->new_value, $row->id]
            );
            $parentsDone += $changed;
            fputcsv($csv, ['affcp_assessment_relationship', $row->id, 'NULL', $row->new_value, $changed ? 'updated' : 'skipped'], ',', '"', '');
        }

        fclose($csv);

        $summary = "assessment_step updated: {$stepsDone} of " . count($steps) . "; parent_affiliate_id updated: {$parentsDone} of " . count($parents) . '.';
        $this->out($summary);
        Logger::info('assessments:backfill-step APPLY done. ' . $summary);

        return true;
    }

    private function out(string $line): void
    {
        echo $line . PHP_EOL;
    }
}
