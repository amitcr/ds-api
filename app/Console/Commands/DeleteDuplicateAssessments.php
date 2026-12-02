<?php
namespace App\Console\Commands;

use App\Core\CommandInterface;

use Illuminate\Database\Capsule\Manager as DB;
use App\Models\ParticipantModel;
use App\Models\AssessmentRelationshipModel;
use App\Models\CouponTrackingModel;
use App\Models\AssessmentModel;
use App\Models\AssessmentPaymentModel;
use App\Models\ReferralModel;
use App\Models\UserModel;
use App\Models\UserMetaModel;
use App\Core\Logger;
use App\Core\Config;
use Carbon\Carbon;

class DeleteDuplicateAssessments implements CommandInterface
{
    public $signature = 'assessments:delete-duplicates';
    public $description = 'Purge temporary participants and their data at 1, 30 and 180 day windows.';

    public function handle($arguments)
    {
        $daysPeriod = [1,30,180];
        foreach($daysPeriod as $days){
            $registeredDate = Carbon::now()->subDays($days)->toDateString();
            $query = ParticipantModel::where('temp', 1)->whereDate('date_registered', '<=', $registeredDate);
            if($days != 180){
                $questionsCompleted = ($days == 30) ? 4 : 1;
                $query->whereHas('assessments', function ($q) use ($questionsCompleted) {
                    $q->whereIn('assessment_status', ['new', 'start'])
                    ->where('questionsCompleted', '<', $questionsCompleted);
                });
            }

            $duplicateParticipants = $query->get(['participant_id', 'user_id']); // fetch only what we need

            if ($duplicateParticipants->isNotEmpty()) {
                $participantIds = $duplicateParticipants->pluck('participant_id');
                $userIds        = $duplicateParticipants->pluck('user_id');

                DB::transaction(function () use ($participantIds, $userIds, $days) {
                    if($days == 30){
                        UserModel::whereIn('ID', $userIds)->delete();
                        UserMetaModel::whereIn('user_id', $userIds)->delete();
                    }else {
                        // 2. Bulk delete related data
                        AssessmentRelationshipModel::whereIn('participant_id', $participantIds)->delete();
                        CouponTrackingModel::whereIn('participant_id', $participantIds)->delete();
                        // Referral rows where the purged participant is the referred visitor or the
                        // referrer, so the Referrals report only counts assessments that still exist.
                        ReferralModel::whereIn('participant_id', $participantIds)
                            ->orWhereIn('referred_by', $participantIds)
                            ->delete();
                        AssessmentModel::whereIn('participant_id', $participantIds)->delete();
                        AssessmentPaymentModel::whereIn('participant_id', $participantIds)->delete();

                        // 3. Delete users and their meta
                        UserModel::whereIn('ID', $userIds)->delete();
                        UserMetaModel::whereIn('user_id', $userIds)->delete();

                        // 4. Delete participants last
                        ParticipantModel::whereIn('participant_id', $participantIds)->delete();
                    }
                });
            }
        }

        // Remove referral rows whose assessment no longer exists, whatever removed it (older purges,
        // manual deletes). The Referrals report joins referrals to assessments, so these rows would
        // otherwise be counted without an assessment behind them.
        $prefix           = DB::connection()->getTablePrefix();
        $referralsTable   = $prefix . (new ReferralModel)->getTable();
        $assessmentsTable = $prefix . (new AssessmentModel)->getTable();
        DB::statement(
            "DELETE r FROM `{$referralsTable}` r
             LEFT JOIN `{$assessmentsTable}` a ON a.assessment_id = r.assessment_id
             WHERE r.assessment_id IS NOT NULL AND a.assessment_id IS NULL"
        );
    }

}