<?php
namespace App\Console\Commands;

use App\Core\CommandInterface;

use App\Models\AssessmentModel;
use App\Models\CouponModel;
use App\Models\UserMetaModel;
use App\Models\PostModel;
use App\Services\Mailjet\ContactsService;
use App\Services\Mailjet\ContactDataService;
use App\Services\Mailjet\ManageContactListService;
use App\Services\Api\ParticipantSessionsService;
use App\Core\Logger;
use App\Core\Config;

/**
 * Adds participants who stopped before paying to the Mailjet follow-up list (Plugin 1 > Settings >
 * Mailjet), with the contact data the follow-up emails use. Plugin 1 takes them out of the
 * workflow when they pay or are soft-deleted.
 *
 * Who is added: participants who used no code, Plugin 2's Default Discount Code, or one of its
 * Direct Codes (Affiliates & Coupons > Settings > Coupons). Participants who used any other code
 * are never added.
 */
class AbandonedAssessmentFollowUp implements CommandInterface
{
    public $signature = 'assessments:abandoned-followup';
    public $description = 'Send Abandoned Assessment Follow up emails via Mailjet';

    /** At most this many participants are added per run, so a backlog is spread over several runs. */
    const PER_RUN = 50;

    protected $contactService;
    protected $contactDataService;
    protected $manageContactListService;
    protected $participantSessionsService;

    public function __construct(){
        $this->contactService = new ContactsService();
        $this->contactDataService = new ContactDataService();
        $this->manageContactListService = new ManageContactListService();
        $this->participantSessionsService = new ParticipantSessionsService();
    }

    public function handle($arguments)
    {
        $defaultListId = get_settings_option('mytemp_settings.assessment_abandoned_list_id');
        if(empty($defaultListId))
            return;

        // Follow-up links are signed with Plugin 1's secret; without it no link could be checked.
        if(followup_link_secret() === ''){
            Logger::error('Follow-up: the link secret is missing. Open wp-admin once so Plugin 1 creates it.');
            return;
        }

        $miniListId = get_settings_option('mytemp_settings.mailjet_mini_list_id') ?: Config::get('app.mailjet_mini_list_id');
        $directCoupons = $this->directCoupons();

        $abandonedAssessments = AssessmentModel::with(['user','payment','couponTracks'])->abandoned()->get();
        if($abandonedAssessments->isEmpty())
            return;

        $added = 0;
        foreach($abandonedAssessments as $assessment){
            if($added >= self::PER_RUN)
                break;

            if(!empty($assessment->details) && isset($assessment->details->subscribed_at))
                continue;

            // Who gets the follow-up: no code, or a Direct Code. Anything else is skipped.
            $directCoupon = null;
            $tracks = $assessment->couponTracks->where('usage_status', '!=', 'expired');
            if($tracks->isNotEmpty()){
                foreach($tracks as $track){
                    if(isset($directCoupons[$track->coupon_id])){
                        $directCoupon = $directCoupons[$track->coupon_id];
                        break;
                    }
                }
                if(empty($directCoupon))
                    continue;
            }

            if(empty($assessment->user) || empty($assessment->payment))
                continue;

            $contactListId = (!empty($directCoupon) && (int) $directCoupon->mini_report === 1 && !empty($miniListId)) ? $miniListId : $defaultListId;

            $contactId = UserMetaModel::where(['user_id' => $assessment->user_id, 'meta_key' => '_mailjet_contact_id'])->value('meta_value');

            $participantName = get_assessment_participant_name($assessment);
            $participantFirstName = get_assessment_participant_name($assessment, 'first');
            $participantLastName = get_assessment_participant_name($assessment, 'last');

            if(empty($contactId)){
                $response = $this->contactService->create(["Name"  => trim($participantName),"Email" =>  $assessment->user->user_email,"IsExcludedFromCampaigns" =>  false]);
                if($response->success()){
                    Logger::info('Contact Creation Response: ', $response->getData());
                    $contact = $response->getData();
                    $contactId = $contact[0]['ID'];
                    UserMetaModel::create(['user_id' => $assessment->user_id, 'meta_key' => '_mailjet_contact_id', 'meta_value' => $contactId]);
                }else{
                    $error = $response->getData();
                    Logger::error('Contact Creation Failed: '.($error['ErrorMessage'] ?? 'unknown error'));
                }
            }

            if(empty($contactId))
                continue;

            // Signed links: Plugin 1's mytemp_mailjet_followup_visit() checks them and logs the participant in.
            $home  = rtrim((string) get_settings_option('home'), '/');
            $query = followup_link_query($assessment->user_id, $assessment->assessment_id);
            $globalPrice = (float) $assessment->payment->global_price;

            $contactData = [
                "Data"   =>  [
                    ["Name" => "name",             "Value" => trim($participantName)],
                    ["Name" => "firstname",        "Value" => $participantFirstName],
                    ["Name" => "lastname",         "Value" => $participantLastName],
                    ["Name" => "userid",           "Value" => md5($assessment->user_id)],
                    ["Name" => "samplereportlink", "Value" => $home."/view-sample-report/?".$query],
                    ["Name" => "customlink",       "Value" => $home."/?".$query],
                    ["Name" => "assessmentid",     "Value" => md5($assessment->assessment_id)],
                    ["Name" => "assessmentprice",  "Value" => $assessment->payment->end_price],
                    ["Name" => "discount",         "Value" => $globalPrice > 0 ? number_format(((($globalPrice - $assessment->payment->end_price) * 100) / $globalPrice), 2) : '0.00'],
                    ["Name" => "purchased",        "Value" => "No"],
                ],
                "ContactID"    =>  $contactId
            ];

            // Results come from the participant session, the same snapshot the PDF report uses
            // (assessment_result_id is empty on new rows, and GraphQL results have no ->details).
            $snapshot = !empty($assessment->session_id)
                ? $this->participantSessionsService->getPDFReportSnapshot((string) $assessment->session_id)
                : null;
            $assessmentResults = $snapshot->selfAssessmentResults->data[0] ?? null;
            if(!empty($assessmentResults) && isset($assessmentResults->id)){
                $ranked = (array) ($assessmentResults->preferenceRankedTemperaments ?? []);
                if(!empty($assessmentResults->preferencePatternTitle)){
                    $contactData["Data"][] = ["Name"  =>  "pattern", "Value"  => strtoupper($assessmentResults->preferencePatternTitle)];
                }
                // Ranked temperaments are DISC letters (D/I/S/C); Mailjet gets the name (e.g. "Sanguine").
                $primary   = mytemp_temperament_parts($ranked[0] ?? '')['name'];
                $secondary = mytemp_temperament_parts($ranked[1] ?? '')['name'];
                if($primary !== ''){
                    $contactData["Data"][] = ["Name"  =>  "primary", "Value"  => $primary];
                }
                if($secondary !== ''){
                    $contactData["Data"][] = ["Name"  =>  "secondary", "Value"  => $secondary];
                }
            }else{
                Logger::warning('Follow-up: no self-assessment result for pattern/primary/secondary', [
                    'assessment_id' => $assessment->assessment_id,
                    'session_id'    => $assessment->session_id,
                    'error'         => $this->participantSessionsService->getLastError(),
                ]);
            }

            $post = PostModel::find(get_settings_option('mytemp_settings.mytemp_mini_report'));
            if(!empty($post)){
                $separator = strpos((string) $post->guid, '?') === false ? '?' : '&';
                $contactData["Data"][] = ["Name"  =>  "minireport", "Value"  => $post->guid.$separator.$query."&sessionId=".md5($assessment->assessment_id)];
            }

            $contactDataResponse = $this->contactDataService->updateById($contactId, $contactData);
            if(!$contactDataResponse->success()){
                $error = $contactDataResponse->getData();
                Logger::error('Contact Data Update Failed: '.($error['ErrorMessage'] ?? 'unknown error'));
                continue;
            }
            Logger::info('Contact Data Updated: ', $contactDataResponse->getData());

            $args = [
                "ContactsLists"    =>  [
                    [
                        "ListID"    =>  $contactListId,
                        "Action"    =>  "addforce" // unsub, addforce, addnoforce, remove
                    ]
                ]
            ];
            $ContactsListResponse = $this->manageContactListService->updateById($contactId, $args);
            if(!$ContactsListResponse->success()){
                $error = $ContactsListResponse->getData();
                Logger::error('Contact List Subscription Failed: '.($error['ErrorMessage'] ?? 'unknown error'));
                continue;
            }
            Logger::info('Contact List Subscription: ', $ContactsListResponse->getData());

            // details is cast to an object (JsonToObjectCast); merge and save back.
            $details = (array) ($assessment->details ?? new \stdClass());
            $updatedDetails = array_replace_recursive($details, ["subscribed_at" => date("Y-m-d H:i:s"), 'listId' => abs((int) $contactListId)]);
            $assessment->details = (object) $updatedDetails;
            $assessment->save();
            $added++;
        }

        if($added > 0){
            Logger::info('Follow-up: '.$added.' participant(s) added to Mailjet.');
        }
    }

    /**
     * The direct-user codes, as coupon_id => coupon: Plugin 2's Default Discount Code (applied to
     * direct users automatically) and its Direct Codes (codes separated by commas or new lines).
     */
    protected function directCoupons(): array
    {
        $raw = (string) get_settings_option('affcp_settings.direct_codes');
        $codes = array_values(array_filter(array_map('trim', preg_split('/[\s,]+/', $raw))));
        $defaultId = (int) get_settings_option('affcp_settings.direct_users_code');
        if(empty($codes) && $defaultId <= 0)
            return [];

        return CouponModel::where(function ($q) use ($codes, $defaultId) {
                if(!empty($codes))
                    $q->whereIn('coupon_code', $codes);
                if($defaultId > 0)
                    $q->orWhere('coupon_id', $defaultId);
            })
            ->get(['coupon_id', 'coupon_code', 'mini_report'])->keyBy('coupon_id')->all();
    }
}
