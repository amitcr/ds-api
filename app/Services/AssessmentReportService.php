<?php
namespace App\Services;

use App\Models\AssessmentModel;
use App\Models\CouponModel;
use App\Models\UserMetaModel;
use App\Models\CouponTrackingModel;
use App\Models\AssessmentRelationshipModel;
use App\Services\Api\SelfAssessmentResultsService;
use App\Services\Api\SelfAssessmentResponsesService;
use App\Services\Api\SelfAssessmentChoicesService;
use App\Services\Api\SelfAssessmentPatternsService;
use App\Services\Api\NeedsAssessmentResponsesService;
use App\Services\Api\NeedsAssessmentChoicesService;
use App\Services\Api\ParticipantSessionsService;
use App\Core\Mail\Mail;
use App\Core\Logger;
use App\Core\Config;
use Carbon\Carbon;
use App\Models\CouponManagerModel;
use App\Services\ReportFileService;
use App\Services\ReportLinkService;

use Spipu\Html2Pdf\Html2Pdf;

class AssessmentReportService
{
    protected $selfAssessmentResultsService;
    protected $selfAssessmentResponsesService;
    protected $selfAssessmentChoicesService;
    protected $selfAssessmentPatternsService;
    protected $needsAssessmentResponsesService;
    protected $needsAssessmentChoicesService;
    protected $participantSessionsService;

    public function __construct(){
        $this->selfAssessmentResultsService = new SelfAssessmentResultsService();
        $this->selfAssessmentResponsesService = new SelfAssessmentResponsesService();
        $this->selfAssessmentChoicesService = new SelfAssessmentChoicesService();
        $this->selfAssessmentPatternsService = new SelfAssessmentPatternsService();
        $this->needsAssessmentResponsesService = new NeedsAssessmentResponsesService();
        $this->needsAssessmentChoicesService = new NeedsAssessmentChoicesService();
        $this->participantSessionsService = new ParticipantSessionsService();
    }

    public function generateReport($assessments, $attr = [], $type = 'collection'){
        Logger::info("generateReport Request came from " . $type . " source", (array) $assessments);
        $chartImageMissingAssessments = [];
        foreach($assessments as $assessment){
            $participantName = get_assessment_participant_name($assessment);
            $participantFirstName = get_assessment_participant_name($assessment, 'first');

            $override = false;
            if(!empty($attr)){
                if(isset($attr['override']) && !empty($attr['override'])){
                    $override = true;
                }
            }
            Logger::info('Assessment override Status '. $assessment->assessment_id .' ' .$override);

            // Upgrade: an old-layout report rebuilt in the current design, once per report. It
            // regenerates, sends its own email instead of the report emails, and sets upgraded_at.
            $upgrade        = !empty($attr['upgrade']);
            // Regenerate: rebuild even if the PDF exists (the old file is kept as a .bak copy).
            $regenerate     = $upgrade || !empty($attr['regenerate']);
            // No report emails (manager, owner, other recipients, participant, payment).
            $suppressEmails = $upgrade || !empty($attr['suppress_emails']);
            if ($upgrade && !empty($assessment->upgraded_at)) {
                Logger::info('Report already upgraded for '.$assessment->assessment_id.'; skipped.');
                continue;
            }

            // review_id identifies the review ROW; its per-assessment `version` drives the
            // PDF/chart "-v{n}" naming and the coach override entry.
            $reviewId = (isset($attr['review_id']) && !empty($attr['review_id'])) ? (int) $attr['review_id'] : null;
            $reviewRow = null;
            $coach_override_id = '';
            $reviewVersion = null;
            if ($override && !empty($reviewId)) {
                $reviewRow = \App\Models\AssessmentReviewModel::find($reviewId);
                $coach_override_id = ($reviewRow && !empty($reviewRow->coach_override_id)) ? $reviewRow->coach_override_id : '';
                $reviewVersion     = ($reviewRow && !empty($reviewRow->version)) ? (int) $reviewRow->version : null;
            }

            // The file name carries the pattern title, which is only known once the snapshot is
            // fetched, so first look for a report that already exists (stored name, then the old
            // name formats) - see ReportFileService.
            if ($override) {
                $existingFile = !empty($reviewRow)
                    ? ReportFileService::findVersion($assessment, $reviewRow, ReportFileService::TYPE_PERSONAL)
                    : (is_file(ReportFileService::pdfDir(true) . ReportFileService::legacyName($assessment)) ? ReportFileService::legacyName($assessment) : '');
            } else {
                $existingFile = ReportFileService::findOriginal($assessment, ReportFileService::TYPE_PERSONAL);
            }

            if ($existingFile !== '' && !$regenerate) {
                if (!$override) {
                    $changed = false;
                    if ($assessment->pdf_status != 1) {
                        Logger::info('Assessment Report already exists for '.$assessment->assessment_id);
                        $assessment->pdf_status = 1;
                        $changed = true;
                    }
                    if (empty($assessment->pdf_filename)) {
                        $assessment->pdf_filename = $existingFile;
                        $changed = true;
                    }
                    if ($changed) {
                        $assessment->save();
                    }
                }
                continue;
            }

            if(get_assessment_chart_image($assessment->assessment_id, '', '', $override, $reviewVersion) && get_assessment_chart_image($assessment->assessment_id, 'single', '', $override, $reviewVersion)){
                Logger::info('Generating Assessment Report for '.$assessment->assessment_id);

                // DS-only: the report language, which selects the template and drives the
                // translated-pattern lookup below. FT is English-only and has neither.
                $assessmentRelationship = AssessmentRelationshipModel::where(['assessment_id' => $assessment->assessment_id])->first();
                $lang = !empty($assessmentRelationship) ? $assessmentRelationship->lang : 'en';

                // Single GraphQL snapshot replaces all previous multi-step fetches.
                $snapshot = $this->participantSessionsService->getPDFReportSnapshot($assessment->session_id);
                if (empty($snapshot)) {
                    Logger::info('Failed to fetch PDF report snapshot for assessment ' . $assessment->assessment_id);
                    // A queued job is retried later instead of finishing without a PDF. The scheduled
                    // bulk run just moves on: its next run picks the assessment up again.
                    if ($type === 'single') {
                        throw new \App\Core\ReportSourceUnavailableException('Scoring-engine snapshot unavailable for assessment ' . $assessment->assessment_id);
                    }
                    continue;
                }

                $assessmentResults = $snapshot->selfAssessmentResults->data[0] ?? null;

                // File name: {id}-{Pattern-Title}-{First-Last}-{date}[-v{n}].pdf. Built BEFORE the
                // Japanese title swap below, so it always carries the English pattern title (owner
                // decision; revisit once the engine supplies Japanese pattern titles).
                $patternTitle = ReportFileService::patternTitle($assessmentResults, $override, $coach_override_id);
                if ($patternTitle === '') {
                    Logger::info('No pattern title for assessment '.$assessment->assessment_id.'; the report name will not include it.');
                }
                $personalReportName = ReportFileService::buildName($assessment, $patternTitle, ($override && !empty($reviewVersion)) ? $reviewVersion : null, false);
                $personalFilePath   = ReportFileService::pdfDir($override) . $personalReportName;

                // DS-only: translate archetype/pattern titles for non-English reports. The scoring
                // engine exposes no translation for pattern titles, so they are mapped locally
                // against the pattern set.
                // NOTE: this needs $assessmentResults->graderId, which the snapshot query does not
                // request — ja titles currently fall back to English. Tracked to fix separately.
                if($lang != 'en'){
                    // Get English patterns (base set to map IDs)
                    $englishPatterns = $this->selfAssessmentPatternsService->list([
                        'graderId' => $assessmentResults->graderId ?? '',
                        'lang'     => 'en'
                    ]);

                    // Build title → ID map
                    $patternMap = [];
                    if (!empty($englishPatterns->data)) {
                        foreach ($englishPatterns->data as $pattern) {
                            $patternMap[trimAndLowerString($pattern->title)] = $pattern->id;
                        }
                    }

                    // Collect all titles we need translations for
                    $titlesToTranslate = [
                        $assessmentResults->preferencePatternTitle ?? '',
                        $assessmentResults->socialPatternTitle ?? '',
                        $assessmentResults->historicalPatternTitle ?? '',
                    ];

                    if (!empty($assessmentResults->coachOverrides[0]->patternTitle)) {
                        $titlesToTranslate[] = $assessmentResults->coachOverrides[0]->patternTitle;
                    }

                    // Extract IDs
                    $requiredIds = [];
                    foreach ($titlesToTranslate as $title) {
                        $titleKey = trimAndLowerString($title);
                        if (isset($patternMap[$titleKey])) {
                            $requiredIds[] = $patternMap[$titleKey];
                        }
                    }

                    // Only fetch translated patterns if lang ≠ en
                    $translatedPatterns = [];
                    if (!empty($requiredIds)) {
                        $translatedPatterns = $this->selfAssessmentPatternsService->list([
                            'graderId' => $assessmentResults->graderId ?? '',
                            'id[$in]'  => $requiredIds,
                            'lang'     => $lang
                        ]);
                    }

                    // Translated titles are best-effort, not a precondition for the report. The
                    // scoring engine still returns English titles for every requested language
                    // (raised with the engine team), and the snapshot query omits graderId, so
                    // this lookup usually comes back empty. Everything else about the report is
                    // correct in the target language, so fall through with the English titles
                    // rather than abandoning the PDF — an empty map simply leaves the titles as
                    // they are below.
                    if(empty($translatedPatterns->data)){
                        Logger::info("No '{$lang}' pattern titles available for assessment_id: ".$assessment->assessment_id." - rendering with English titles.");
                        $translatedPatterns = (object) ['data' => []];
                    }

                    // Build ID → translated title map
                    $translatedMap = [];
                    foreach ($translatedPatterns->data as $tp) {
                        $translatedMap[$tp->id] = $tp->title;
                    }

                    // Replace values in results
                    foreach ($titlesToTranslate as $title) {
                        $titleKey = trimAndLowerString($title);
                        if (isset($patternMap[$titleKey])) {
                            $id = $patternMap[$titleKey];
                            if (isset($translatedMap[$id])) {
                                if ($titleKey === trimAndLowerString($assessmentResults->preferencePatternTitle)) {
                                    $assessmentResults->preferencePatternTitle = $translatedMap[$id];
                                }
                                if ($titleKey === trimAndLowerString($assessmentResults->socialPatternTitle)) {
                                    $assessmentResults->socialPatternTitle = $translatedMap[$id];
                                }
                                if ($titleKey === trimAndLowerString($assessmentResults->historicalPatternTitle)) {
                                    $assessmentResults->historicalPatternTitle = $translatedMap[$id];
                                }
                                if (!empty($assessmentResults->coachOverrides[0]->patternTitle) &&
                                    $titleKey === trimAndLowerString($assessmentResults->coachOverrides[0]->patternTitle)) {
                                    $assessmentResults->coachOverrides[0]->patternTitle = $translatedMap[$id];
                                }
                            }
                        }
                    }
                }

                // --- Page 28: Self Assessment Choices ---
                $dMostChoices  = $iMostChoices  = $sMostChoices  = $cMostChoices  = [];
                $dLeastChoices = $iLeastChoices = $sLeastChoices = $cLeastChoices = [];

                $selfResponses = $snapshot->selfAssessmentResponses->data ?? [];
                foreach ($selfResponses as $selfResponse) {
                    if (!empty($selfResponse->mostChoice)) {
                        // Group by the most choice's own temperament (was read from leastChoice).
                        $temperament = strtoupper($selfResponse->mostChoice->temperament ?? '');
                        switch ($temperament) {
                            case 'D': $dMostChoices[] = $selfResponse->mostChoice; break;
                            case 'I': $iMostChoices[] = $selfResponse->mostChoice; break;
                            case 'S': $sMostChoices[] = $selfResponse->mostChoice; break;
                            case 'C': $cMostChoices[] = $selfResponse->mostChoice; break;
                        }
                    }
                    if (!empty($selfResponse->leastChoice)) {
                        $temperament = strtoupper($selfResponse->leastChoice->temperament ?? '');
                        switch ($temperament) {
                            case 'D': $dLeastChoices[] = $selfResponse->leastChoice; break;
                            case 'I': $iLeastChoices[] = $selfResponse->leastChoice; break;
                            case 'S': $sLeastChoices[] = $selfResponse->leastChoice; break;
                            case 'C': $cLeastChoices[] = $selfResponse->leastChoice; break;
                        }
                    }
                }

                // --- Page 29: Needs Assessment Choices (sorted by priority ascending) ---
                $needsResponses = $snapshot->needsAssessmentResponses->data ?? [];
                usort($needsResponses, function ($a, $b) {
                    return (int) ($a->priority ?? 0) - (int) ($b->priority ?? 0);
                });
                $needsAssessmentChoices       = new \stdClass();
                $needsAssessmentChoices->data = array_values(array_filter(array_map(
                    function ($r) { return $r->choice ?? null; },
                    $needsResponses
                )));

                // Referral share block (report end + payment email): the active Promotional Code
                // when sharing is on, and the participant's signed share-page link.
                $promotionalCoupon = referral_promotional_coupon();
                $referralShareUrl  = $promotionalCoupon ? referral_share_page_url($assessment->participant_id) : null;

                // Render the template with PHP variables. DS keeps one template per language,
                // falling back to English for any language without its own layout yet.
                $reportTemplate = PROJECT_ROOT . "/api/resources/views/template-report-{$lang}.php";
                if (!file_exists($reportTemplate)) {
                    Logger::info("No report template for '{$lang}', using English for assessment_id: ".$assessment->assessment_id);
                    $reportTemplate = PROJECT_ROOT . '/api/resources/views/template-report-en.php';
                }

                ob_start();
                include $reportTemplate;
                $personalReportHtml = ob_get_clean();

                if ($regenerate) {
                    self::backupExisting($personalFilePath);
                }
                $this->createPDFReportFile($personalFilePath, $personalReportHtml, ['layout' => array(215,307), 'spacing' => array(0,0,0,0)]);

                // The original report's name is stored on the assessment (saved with pdf_status below).
                if (!$override) {
                    $assessment->pdf_filename = $personalReportName;
                }

                // Mark this validation's report as generated on the review row.
                if ($override && !empty($reviewId)) {
                    \App\Models\AssessmentReviewModel::where('id', $reviewId)->update([
                        'pdf_generated' => 1,
                        'pdf_filename'  => $personalReportName,
                        'updated_at'    => date('Y-m-d H:i:s'),
                    ]);
                }

                $holdReport = false;
                $coupon     = null;
                // Valdiate If Manager Report Required
                $assessmentCoupon = CouponTrackingModel::where(['assessment_id' => $assessment->assessment_id, 'usage_status' => 'completed'])->orderBy('id', 'ASC')->first();
                if(!empty($assessmentCoupon)){
                    $coupon = CouponModel::with('user','affiliate','company')->find($assessmentCoupon->coupon_id);
                    if(!empty($coupon)){
                        $holdReport = $coupon->hold_report ??0;
                        $managerReportName = $managerFilePath = '';

                        // Manager report applies when the coupon enables it OR the assessment was marked
                        // manager-enabled by an on-demand "Create Manager Report" request (so future
                        // validations keep generating their manager version too).
                        $managerReportEnabled = ($coupon->manager_report == 1)
                            || ( ! empty($assessment->details) && ! empty($assessment->details->manager_report_enabled) );

                        if($managerReportEnabled){
                            Logger::info("Genrating Assessment Manager Report ");

                            // Single source of manager-report generation (also used by GenerateManagerReportJob).
                            $managerResult = $this->generateManagerReport($assessment, $override, $reviewRow, $snapshot, $regenerate);
                            if (is_array($managerResult)) {
                                $managerReportName = $managerResult['name'];
                                $managerFilePath   = $managerResult['path'];

                                // Manager email only on the original run, and only when just generated.
                                // One email per manager, each with their own report links.
                                if (!$override && !$suppressEmails && !empty($managerResult['generated'])) {
                                    $managers = CouponManagerModel::with('user')->where('coupon_id', $coupon->coupon_id)->get();
                                    foreach ($managers as $manager) {
                                        $managerEmail = $manager->user->user_email ?? '';
                                        if (empty($managerEmail)) {
                                            continue;
                                        }
                                        $sendTo = Config::get('app.env') == "local" ? Config::get('app.email') : $managerEmail;
                                        if(!empty($sendTo)){
                                            Mail::send($sendTo, 'New Assessment Profile', 'manager-assessment-notification', ['assessment' => $assessment, 'coupon' => $coupon, 'personalFilePath' => $personalFilePath, 'personalReportName' => $personalReportName , 'managerFilePath' => $managerFilePath, 'managerReportName' => $managerReportName, "participantName" => $participantName,
                                                'personalLink' => ReportLinkService::create((int) $assessment->assessment_id, 'personal', $managerEmail, 'manager', (int) $manager->user_id),
                                                'managerLink'  => ReportLinkService::create((int) $assessment->assessment_id, 'manager', $managerEmail, 'manager', (int) $manager->user_id),
                                            ]);
                                        }
                                    }
                                }
                            }
                        }

                        if(!$override && !$suppressEmails){
                            $ownerEmail = $coupon->user->user_email ?? '';
                            $ownerRole  = !empty($coupon->company_id) ? 'company' : 'affiliate';
                            $sendTo = Config::get('app.env') == "local" ? Config::get('app.email') : $ownerEmail;
                            if(!empty($sendTo) && !empty($ownerEmail)){
                                Mail::send($sendTo, 'New Assessment Profile', 'affiliate-company-assessment-notification', ['assessment' => $assessment, 'coupon' => $coupon, 'personalFilePath' => $personalFilePath, 'personalReportName' => $personalReportName , 'managerFilePath' => $managerFilePath, 'managerReportName' => $managerReportName, "participantName" => $participantName,
                                    'personalLink' => ReportLinkService::create((int) $assessment->assessment_id, 'personal', $ownerEmail, $ownerRole, (int) $coupon->user_id),
                                    'managerLink'  => !empty($managerFilePath) ? ReportLinkService::create((int) $assessment->assessment_id, 'manager', $ownerEmail, $ownerRole, (int) $coupon->user_id) : '',
                                ]);
                            }

                            // Other recipients: one email each, with their own link.
                            if(!empty($coupon->other_recipients)){
                                foreach (array_filter(array_map('trim', explode(',', (string) $coupon->other_recipients))) as $recipientEmail) {
                                    $sendTo = Config::get('app.env') == "local" ? Config::get('app.email') : $recipientEmail;
                                    if(!empty($sendTo)){
                                        Mail::send($sendTo, 'New Assessment Profile', 'assessment-notification-recipients', ['assessment' => $assessment, 'personalFilePath' => $personalFilePath, 'personalReportName' => $personalReportName, "participantName" => $participantName,
                                            'personalLink' => ReportLinkService::create((int) $assessment->assessment_id, 'personal', $recipientEmail, 'recipient'),
                                        ]);
                                    }
                                }
                            }
                        }
                    }
                }

                // A manager report can also be enabled on demand ("Create Manager Report")
                // for an assessment that has no coupon at all. The block above is gated on
                // a completed coupon, so without this a re-validation would produce only the
                // personal version and silently skip its manager counterpart.
                if( empty($coupon)
                    && ! empty($assessment->details)
                    && ! empty($assessment->details->manager_report_enabled) ){

                    Logger::info("Genrating Assessment Manager Report (enabled on demand, no coupon)");
                    $this->generateManagerReport($assessment, $override, $reviewRow, $snapshot, $regenerate);
                }

                if(!$override && !$suppressEmails){
                    $participantEmail = $assessment->user->user_email ?? '';
                    // One link for the participant, used by both emails below (none while the report is held).
                    $participantLink = ($holdReport == false && !empty($participantEmail))
                        ? ReportLinkService::create((int) $assessment->assessment_id, 'personal', $participantEmail, 'participant', (int) $assessment->user_id)
                        : '';

                    if($holdReport == false){
                        $sendTo = Config::get('app.env') == "local" ? Config::get('app.email') : $participantEmail;
                        if(!empty($sendTo)){
                            Mail::send($sendTo, 'Your DISC Assessment Profile', 'participant-assessment-notification', ['assessment' => $assessment, 'personalFilePath' => $personalFilePath, 'personalReportName' => $personalReportName, "participantName" => $participantName, 'personalLink' => $participantLink]);
                        }
                    }

                    // The payment thank-you is never re-sent on a regenerate run.
                    if(!$regenerate && $assessment->payment->end_price > 0){
                        $sendTo = Config::get('app.env') == "local" ? Config::get('app.email') : $participantEmail;
                        if(!empty($sendTo)){
                            $assessmentCoupons = CouponTrackingModel::where(['assessment_id' => $assessment->assessment_id, 'usage_status' => 'completed'])->orderBy('id', 'ASC')->get();
                            Mail::send($sendTo, 'Thank you for your payment', 'assessment-payment-notification', ['assessment' => $assessment, 'personalFilePath' => $personalFilePath, 'personalReportName' => $personalReportName, 'assessmentCoupons' => $assessmentCoupons, 'promotionalCoupon' => $promotionalCoupon, 'referralShareUrl' => $referralShareUrl, "participantName" => $participantName, "holdReport" => $holdReport, 'personalLink' => $participantLink]);
                        }
                    }
                }

                // Mark as generated
                $assessment->pdf_status = 1;
                if ($upgrade) {
                    $assessment->upgraded_at = date('Y-m-d H:i:s');
                }
                $assessment->save();

                // Upgrade: the participant's own email (none while the report is held).
                if ($upgrade && $holdReport == false) {
                    $participantEmail = $assessment->user->user_email ?? '';
                    $sendTo = Config::get('app.env') == "local" ? Config::get('app.email') : $participantEmail;
                    if (!empty($sendTo) && !empty($participantEmail)) {
                        Mail::send($sendTo, 'Report Upgrade - Your DISC Report has been updated!', 'participant-report-upgrade-notification', [
                            'assessment'      => $assessment,
                            'participantName' => $participantName,
                            'personalLink'    => ReportLinkService::create((int) $assessment->assessment_id, 'personal', $participantEmail, 'participant', (int) $assessment->user_id),
                        ]);
                    }
                    Logger::info('Report upgraded for '.$assessment->assessment_id);
                }
            }else{
                // TODO:
                $chartImageMissingAssessments[] = $assessment;
            }
        }

        // Ids of assessments whose charts were missing — used by the job worker to HOLD + retry.
        $missingAssessmentIds = array_map(function ($assessment) {
            return $assessment->assessment_id;
        }, $chartImageMissingAssessments);

        if(!empty($chartImageMissingAssessments)){
            $sendEmail = false;
            if($type == "single"){
                $sendEmail = true;
            }else if(date("i") == '00'){
                $sendEmail = true;
            }
            if($sendEmail == false)
                return $missingAssessmentIds;

            $sendTo = Config::get('app.env') == "local" ? Config::get('app.email') : get_settings_option('admin_email');
            if(!empty($sendTo)){
                Mail::send($sendTo, 'Urgent: Assessment Charts are missing', 'assessment-images-missing', ['assessments' => $chartImageMissingAssessments]);
            }
        }

        return $missingAssessmentIds;
    }

    public function generateManagerReport($assessment, $override = false, $review = null, $snapshot = null, $regenerate = false)
    {
        $participantName      = ucfirst(get_assessment_participant_name($assessment));
        $participantFirstName = ucfirst(get_assessment_participant_name($assessment, 'first'));

        // Version + override entry come from the review (only for validated versions).
        $reviewId          = ($override && $review && !empty($review->id)) ? (int) $review->id : null;
        $reviewVersion     = ($override && $review && !empty($review->version)) ? (int) $review->version : null;
        $coach_override_id = ($override && $review && !empty($review->coach_override_id)) ? $review->coach_override_id : '';

        // Idempotent - skip if this version's manager report already exists (stored name or old name format).
        if ($override) {
            $existingFile = !empty($review)
                ? ReportFileService::findVersion($assessment, $review, ReportFileService::TYPE_MANAGER)
                : (is_file(ReportFileService::pdfDir(true) . ReportFileService::legacyName($assessment, null, true)) ? ReportFileService::legacyName($assessment, null, true) : '');
        } else {
            $existingFile = ReportFileService::findOriginal($assessment, ReportFileService::TYPE_MANAGER);
        }
        if ($existingFile !== '' && !$regenerate) {
            if (!$override && empty($assessment->manager_pdf_filename)) {
                \App\Models\AssessmentModel::where('assessment_id', $assessment->assessment_id)->update(['manager_pdf_filename' => $existingFile]);
                $assessment->manager_pdf_filename = $existingFile;
            }
            return ['name' => $existingFile, 'path' => ReportFileService::pdfDir($override) . $existingFile, 'generated' => false];
        }

        // Fetch the snapshot if the caller didn't pass one (e.g. the on-demand job).
        if (empty($snapshot)) {
            $snapshot = $this->participantSessionsService->getPDFReportSnapshot($assessment->session_id);
        }
        if (empty($snapshot)) {
            Logger::info('Manager report generation: failed to fetch snapshot for assessment ' . $assessment->assessment_id);
            // Only reached without a caller snapshot (the manager report job): retried by the worker.
            throw new \App\Core\ReportSourceUnavailableException('Scoring-engine snapshot unavailable for the manager report of assessment ' . $assessment->assessment_id);
        }

        $assessmentResults = $snapshot->selfAssessmentResults->data[0] ?? null;

        // File name: {id}-{Pattern-Title}-{First-Last}-{date}-Manager-Report[-v{n}].pdf (English title).
        $patternTitle      = ReportFileService::patternTitle($assessmentResults, $override, $coach_override_id);
        $managerReportName = ReportFileService::buildName($assessment, $patternTitle, ($override && !empty($reviewVersion)) ? $reviewVersion : null, true);
        $managerFilePath   = ReportFileService::pdfDir($override) . $managerReportName;

        // Needs Assessment Choices (sorted by priority ascending) — consumed by the template.
        $needsResponses = $snapshot->needsAssessmentResponses->data ?? [];
        usort($needsResponses, function ($a, $b) {
            return (int) ($a->priority ?? 0) - (int) ($b->priority ?? 0);
        });
        $needsAssessmentChoices       = new \stdClass();
        $needsAssessmentChoices->data = array_values(array_filter(array_map(
            function ($r) { return $r->choice ?? null; },
            $needsResponses
        )));

        // Render the template ($override + $coach_override_id + the result/choices are in scope).
        ob_start();
        include PROJECT_ROOT . '/api/resources/views/template-manager-report.php';
        $managerReportHtml = ob_get_clean();

        if ($regenerate) {
            self::backupExisting($managerFilePath);
        }
        $this->createPDFReportFile($managerFilePath, $managerReportHtml, ['layout' => 'A4', 'spacing' => array(10, 5, 10, 5)]);

        // Store the name: on the assessment for the original, on the review row for a validated version.
        if (!$override) {
            \App\Models\AssessmentModel::where('assessment_id', $assessment->assessment_id)->update(['manager_pdf_filename' => $managerReportName]);
            $assessment->manager_pdf_filename = $managerReportName;
        }
        if ($override && !empty($reviewId)) {
            \App\Models\AssessmentReviewModel::where('id', $reviewId)->update([
                'manager_pdf_generated' => 1,
                'manager_pdf_filename'  => $managerReportName,
                'updated_at'            => date('Y-m-d H:i:s'),
            ]);
        }

        return ['name' => $managerReportName, 'path' => $managerFilePath, 'generated' => true];
    }

    /**
     * Regenerate runs keep the report they replace: an existing file at the same path is renamed
     * to "{name}.bak-{YmdHis}" (a new name, e.g. a new pattern title, leaves the old file as is).
     */
    protected static function backupExisting(string $filePath): void
    {
        if ($filePath === '' || !is_file($filePath)) {
            return;
        }
        $backupPath = $filePath . '.bak-' . date('YmdHis');
        if (!@rename($filePath, $backupPath)) {
            Logger::info('Regenerate: failed to back up existing report ' . $filePath);
        }
    }

    /** Report fonts kept in the repo (vendor/ is rebuilt by composer install and would lose them). */
    const PDF_FONT_DIR = '/api/resources/fonts/pdf/';

    /**
     * Registers the report fonts (Proxima Nova, Noto Sans JP) from resources/fonts/pdf with html2pdf,
     * so PDFs no longer depend on font files copied into vendor/tecnickcom/tcpdf/fonts.
     * Each definition file is its own family, as the templates name them (e.g. proxima_novabold,
     * notosansjpb); notosansjp also gets notosansjpb as its bold, for font-weight: bold.
     *
     * Only fonts the HTML names are registered: tcpdf embeds every registered font, used or not.
     */
    public static function registerPdfFonts(Html2Pdf $html2pdf, string $html = ''): void
    {
        $dir  = PROJECT_ROOT . self::PDF_FONT_DIR;
        $used = strtolower($html);
        foreach (glob($dir . '*.php') ?: [] as $file) {
            $family = basename($file, '.php');
            if ($html === '' || preg_match('/font-family\s*:\s*[\'"]?' . preg_quote($family, '/') . '[\'"]?\s*[;,"\'}]/', $used)) {
                $html2pdf->addFont($family, '', $file);
            }
        }
        if (is_file($dir . 'notosansjpb.php') && ($html === '' || preg_match('/font-family\s*:\s*[\'"]?notosansjp[\'"]?\s*[;,"\'}]/', $used))) {
            $html2pdf->addFont('notosansjp', 'B', $dir . 'notosansjpb.php');
        }
    }

    protected function createPDFReportFile(string $filePath = '', string $html = '', array $attributes = []){
        if(empty($filePath) || empty($html) || empty($attributes))
            return false;

        // Generate PDF
        $start = microtime(true);
        $html2pdf = new Html2Pdf('P', $attributes['layout'], 'fr', true, 'UTF-8', $attributes['spacing']);
        self::registerPdfFonts($html2pdf, $html);
        $html2pdf->pdf->SetDisplayMode('fullpage');
        $html2pdf->setTestTdInOnePage(false);
        $html2pdf->writeHTML($html);
        Logger::info("HTML parsing took " . (microtime(true) - $start) . " sec");
        // Save PDF file
        $html2pdf->output($filePath, 'F'); // 'F' = Save to file
        Logger::info("Output writing took " . (microtime(true) - $start) . " sec (total)");
        return true;
    }

    protected function fetchNeedsAssessmentChoices($assessment, $lang = 'en'){
        $needsChoicesResponse = $this->needsAssessmentResponsesService->list(['participantSessionId' => $assessment->session_id]);
        if(!isset($needsChoicesResponse->data) || empty($needsChoicesResponse->data)){
            return;
        }
        $queryParams = ["surveyId=".$assessment->needs_survey_id, "lang=".$lang];
        foreach($needsChoicesResponse->data as $index=>$choicedata){
            $queryParams[] = 'id[$in]='.$choicedata->choiceId;
        }

        if(empty($queryParams)){
            return;
        }

        $needsAssessmentChoices = $this->needsAssessmentChoicesService->listByQueryParams( $queryParams );
        if(!isset($needsAssessmentChoices->data) || empty($needsAssessmentChoices->data)){                    
            return;
        }

        return $needsAssessmentChoices;
    }
}