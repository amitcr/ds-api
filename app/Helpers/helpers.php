<?php
use App\Models\OptionsModel;
use App\Models\PostModel;
use App\Models\UserMetaModel;
use App\Core\Config;

if (!function_exists('dd')) {
    function dd(...$vars) {
        foreach ($vars as $v) {
            echo "<pre>";
            var_dump($v);
            echo "</pre>";
        }
        die(1);
    }
}

if (!function_exists('pr')) {
    function pr(...$vars) {
        foreach ($vars as $v) {
            echo "<pre>";
            print_r($v);
            echo "</pre>";
        }        
    }
}


if(!function_exists('get_personal_report_global_price')){
    function get_personal_report_global_price(){
        $settings = get_mytemp_settings();
        if(empty($settings))
            return;

        return $settings['assessment_price'];
    }
}

// Get Assessment Self Questions Page Link
if(!function_exists('get_assessment_self_page_link')){
    function get_assessment_self_page_link(){
        $page_id = get_assessment_self_page_id();
        if(empty($page_id))
            return;

        $post = PostModel::find($page_id);
        if(empty($post))
            return;

        return $post->guid;
    }
}

// Get Assessment Self Questions Page ID
if(!function_exists('get_assessment_self_page_id')){
    function get_assessment_self_page_id(){
        $settings = get_mytemp_settings();
        if(empty($settings))
            return;

        return $settings['mytemp_questions'];
    }
}


// Get Assessment Self Questions Page Link
if(!function_exists('get_assessment_needs_page_link')){
    function get_assessment_needs_page_link(){
        $page_id = get_assessment_needs_page_id();
        if(empty($page_id))
            return;

        $post = PostModel::find($page_id);
        if(empty($post))
            return;

        return $post->guid;
    }
}

// Get Assessment Needs Choices Page ID
if(!function_exists('get_assessment_needs_page_id')){
    function get_assessment_needs_page_id(){
        $settings = get_mytemp_settings();
        if(empty($settings))
            return;

        return $settings['mytemp_needassessment'];
    }
}

// Get Assessment Payment Page Link
if(!function_exists('get_assessment_payment_page_link')){
    function get_assessment_payment_page_link(){
        $page_id = get_assessment_payment_page_id();
        if(empty($page_id))
            return;

        $post = PostModel::find($page_id);
        if(empty($post))
            return;

        return $post->guid;
    }
}

// Get Assessment Payment Page ID
if(!function_exists('get_assessment_payment_page_id')){
    function get_assessment_payment_page_id(){
        $settings = get_mytemp_settings();
        if(empty($settings))
            return;

        return $settings['mytemp_payment_page'];
    }
}

if(!function_exists('get_mytemp_settings')){
    function get_mytemp_settings(){
        $settings = OptionsModel::where('option_name', 'mytemp_settings')->first();
        return unserialize($settings->option_value);
    }
}

if (!function_exists('get_settings_option')) {
    function get_settings_option($key)
    {
        // Case 1: dot notation string ("option.key1.key2")
        if (is_string($key) && strpos($key, '.') !== false) {
            $parts = explode('.', $key);
            $optionName = array_shift($parts);

            $option = OptionsModel::where('option_name', $optionName)->first();
            if (!$option) {
                return null;
            }

            $value = maybe_unserialize($option->option_value);

            foreach ($parts as $nestedKey) {
                if (is_array($value) && array_key_exists($nestedKey, $value)) {
                    $value = $value[$nestedKey];
                } else {
                    return null; // nested key not found
                }
            }
            return $value;
        }

        // Case 2: simple string (direct option_name)
        if (is_string($key)) {
            $option = OptionsModel::where('option_name', $key)->first();
            if (!$option) {
                return null;
            }
            return maybe_unserialize($option->option_value);
        }

        // Case 3: array syntax ['option_name' => ['nested_key']]
        if (is_array($key)) {
            $optionName = array_key_first($key);
            $nestedKeys = $key[$optionName];

            $option = OptionsModel::where('option_name', $optionName)->first();
            if (!$option) {
                return null;
            }

            $value = maybe_unserialize($option->option_value);

            foreach ((array)$nestedKeys as $nestedKey) {
                if (is_array($value) && array_key_exists($nestedKey, $value)) {
                    $value = $value[$nestedKey];
                } else {
                    return null;
                }
            }
            return $value;
        }

        return null;
    }
}


if (!function_exists('maybe_unserialize')) {
    function maybe_unserialize($original) {
        if (is_serialized($original)) {
            return @unserialize($original);
        }
        return $original;
    }
}

if (!function_exists('is_serialized')) {
    function is_serialized($data) {
        // simple check
        return ($data === 'b:0;' || @unserialize($data) !== false);
    }
}

if(!function_exists('get_app_option')){
    function get_app_option($key = ''){
        if(empty($key))
            return;

        $config = Config::get('app');
        return isset($config[$key]) ? $config[$key] : '';
    }
}

if(!function_exists('get_logo_url')){
    function get_logo_url(){
        return get_settings_option('home').'resources/images/logo.png';
    }
}

if(!function_exists('get_assessment_chart_image')){
    function get_assessment_chart_image(int $assessment_id, string $imageType = '', string $returnType = '', $override = false, $version = null){
        if(empty($assessment_id) || $assessment_id == 0)
            return false;

        $prefix = !empty($imageType) ? $imageType.'_chart_' : 'chart_';

        if($override == true){
            // Each validation has its own versioned chart (e.g. chart_123_v2.png), where the
            // suffix is the review's per-assessment `version`. Explicit $version wins; otherwise
            // use the latest validated review's version.
            if(empty($version)){
                $review = \App\Models\AssessmentReviewModel::where('assessment_id', $assessment_id)
                    ->where('status', 'validated')
                    ->orderBy('id', 'desc')
                    ->first();
                $version = $review ? (int) $review->version : 0;
            }
            $suffix = !empty($version) ? '_v'.$version : '';

            $dir = PROJECT_ROOT.'/assessments/override/images/';
            $url = get_settings_option('home').'assessments/override/images/';

            $versionedName = $prefix.$assessment_id.$suffix.'.png';
            $legacyName    = $prefix.$assessment_id.'.png';

            if(file_exists($dir.$versionedName)){
                $imageName = $versionedName;
            }elseif(file_exists($dir.$legacyName)){
                // Fall back to the pre-versioning override chart.
                $imageName = $legacyName;
            }else{
                return false;
            }

            return (empty($returnType) || $returnType == "url") ? $url.$imageName : $dir.$imageName;
        }

        // Original (non-override) report chart — unversioned.
        $imageName = $prefix.$assessment_id.'.png';
        $filePath  = PROJECT_ROOT.'/assessments/images/'.$imageName;
        if(file_exists($filePath)){
            return (empty($returnType) || $returnType == "url") ? get_settings_option('home').'assessments/images/'.$imageName : $filePath;
        }

        return false;
    }
}

if(!function_exists('isJapanese')){
    function isJapanese($string = ''){
        if(empty($string))
            return false;

        return preg_match('/[\x{4E00}-\x{9FBF}\x{3040}-\x{309F}\x{30A0}-\x{30FF}]/u', $string);
    }
}

if (!function_exists('trimAndLowerString')) {
    function trimAndLowerString(?string $str): string {
        return strtolower(trim((string)$str));
    }
}

if(!function_exists('isEnglish')){
    function isEnglish($string) {
        // Any non-ASCII byte means the string carries multi-byte characters.
        // (Replaces strlen() != strlen(utf8_decode()) — utf8_decode() is deprecated in PHP 8.2.)
        if (preg_match('/[^\x00-\x7F]/', (string) $string))
            return false;

        return true;
    }
}

if(!function_exists('addCustomLineBreak')){
    function addCustomLineBreak($string, $length){
        if(!isJapanese($string))
            return $string;
            
        return chunk_split_unicode($string, $length, " ");	
    }
}

if(!function_exists('chunk_split_unicode')){
    function chunk_split_unicode($str, $l = 76, $e = "\r\n") {
        $tmp = array_chunk(
            preg_split("//u", $str, -1, PREG_SPLIT_NO_EMPTY), $l);
        $str = "";
        foreach ($tmp as $t) {
            $str .= join("", $t) . $e;
        }
        return $str;
    }
}

if(!function_exists('mytemp_custom_length_array_chunks')){
    function mytemp_custom_length_array_chunks($array = array(), $length = ''){
        if(empty($length))
            return $array;

        if(!empty($array) )
            $array = array_chunk($array,$length);
        
        return $array;
    }
}

if(!function_exists('get_assessment_participant_name')){
    function get_assessment_participant_name($assessment, $nameType = 'full'){
        if(empty($assessment))
            return '';

        // Add the space only when there is a last name: "Amit " would become "Amit--" in report file names.
        $participantName = !empty($assessment->first_name) ? trim($assessment->first_name.(!empty($assessment->last_name) ? ' '.$assessment->last_name : '')) : (isset($assessment->user) ? $assessment->user_display_name : '');
        $participantFirstName = !empty($assessment->first_name) ? $assessment->first_name : '';
        if(empty($participantName)){
            $participantFirstName = UserMetaModel::where(['user_id' => $assessment->user_id, 'meta_key' => 'first_name'])->value('meta_value');
            $participantLastName = UserMetaModel::where(['user_id' => $assessment->user_id, 'meta_key' => 'last_name'])->value('meta_value');

            if(!empty($participantFirstName)){
                $participantName = $participantFirstName;
                if(!empty($participantLastName)){
                    $participantName .= ' '.$participantLastName;
                }
            }
        }
        if($nameType == 'first')
            return $participantFirstName;
        else if($nameType == 'last')
            return $participantLastName;
        else
            return $participantName;
    }
}

if(!function_exists('mytemp_temperament_parts')){
    /**
     * Resolve a temperament into its DISC letter, short label and full name.
     *
     * The scoring engine now ranks temperaments as DISC letters, so report views take
     * their heading letter and wording from here instead of matching on the legacy
     * temperament names. FT's build of this helper returns the four-temperaments
     * wording (Chol/Choleric ...); DS is a DISC product, so the label is the letter
     * itself and the name is the DISC trait, matching what the report templates render.
     *
     * Legacy names are still accepted as input so a result stored before the GraphQL
     * cutover resolves the same way.
     */
    function mytemp_temperament_parts($temperament = '') {
        $map = [
            'D' => ['letter' => 'D', 'label' => 'D', 'name' => 'Dominance'],
            'I' => ['letter' => 'I', 'label' => 'I', 'name' => 'Influence'],
            'S' => ['letter' => 'S', 'label' => 'S', 'name' => 'Steadiness'],
            'C' => ['letter' => 'C', 'label' => 'C', 'name' => 'Compliance'],
        ];

        // Allow a full temperament name as input too.
        $names = ['CHOLERIC' => 'D', 'SANGUINE' => 'I', 'PHLEGMATIC' => 'S', 'MELANCHOLY' => 'C'];

        $key = strtoupper(trim((string) $temperament));
        if (isset($names[$key])) {
            $key = $names[$key];
        }

        return isset($map[$key]) ? $map[$key] : ['letter' => '', 'label' => '', 'name' => ''];
    }
}
if (!function_exists('report_link_text')) {
    /**
     * Text for emailed report links (pages and the link-renewed email), from
     * resources/lang/report-links.php. English only: in DS only the assessment funnel and the PDF
     * report are translated.
     *
     * @param string $key  Entry key.
     * @param array  $vars Placeholder values, e.g. ['days' => 7] replaces {days}.
     */
    function report_link_text(string $key, array $vars = []): string {
        static $table = null;
        if ($table === null) {
            $table = require PROJECT_ROOT . '/api/resources/lang/report-links.php';
        }
        $text = $table[$key] ?? $key;
        foreach ($vars as $name => $value) {
            $text = str_replace('{' . $name . '}', (string) $value, $text);
        }
        return $text;
    }
}

/* -------------------------------------------------------------------------
 * Participant code sharing (referral links)
 *
 * Plugin 2 signs the referrer's participant ID in every referral link (affcp_referral_signature()
 * in wp-affiliates-coupons/includes/coupon-functions.php). The report and the payment email link
 * to the share page the same way, so both sides use the secret in the options table.
 * ---------------------------------------------------------------------- */

if (!function_exists('referral_secret')) {
    /**
     * The secret referral links are signed with (option affcp_referral_secret). Created when
     * missing, the same way Plugin 2 does; the unique option_name keeps one value if both race.
     */
    function referral_secret(): string {
        $secret = (string) (OptionsModel::where('option_name', 'affcp_referral_secret')->value('option_value') ?? '');
        if ($secret === '') {
            $chars = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
            $new = '';
            for ($i = 0; $i < 64; $i++) {
                $new .= $chars[random_int(0, strlen($chars) - 1)];
            }
            OptionsModel::query()->insertOrIgnore(['option_name' => 'affcp_referral_secret', 'option_value' => $new, 'autoload' => 'yes']);
            $secret = (string) OptionsModel::where('option_name', 'affcp_referral_secret')->value('option_value');
        }
        return $secret;
    }
}

if (!function_exists('referral_signature')) {
    /** 12-hex-character signature for a referrer's participant ID. */
    function referral_signature($participantId): string {
        return substr(hash_hmac('sha256', 'referral|' . (int) $participantId, referral_secret()), 0, 12);
    }
}

if (!function_exists('referral_promotional_coupon')) {
    /**
     * The active Promotional Code when participant sharing is switched on (Plugin 2 settings,
     * "Refer" tab), otherwise null.
     */
    function referral_promotional_coupon() {
        if (empty(get_settings_option('affcp_settings.is_promotional'))) {
            return null;
        }
        $code = get_settings_option('affcp_settings.promotional_code');
        if (empty($code)) {
            return null;
        }
        return \App\Models\CouponModel::where('coupon_code', $code)
            ->where('is_promotional', 1)
            ->where('status', 'active')
            ->orderBy('coupon_id', 'desc')
            ->first();
    }
}

if (!function_exists('referral_share_page_url')) {
    /**
     * A participant's share page: {home}/{share page slug}/?src={id}q{signature}. The page is the
     * "Share Code Landing Page" setting; without it, /share/ is used.
     */
    function referral_share_page_url($participantId): string {
        $slug = 'share';
        $pageId = get_settings_option('affcp_settings.affcp_promotional_code_page');
        if (!empty($pageId)) {
            $post = PostModel::find($pageId);
            if ($post && !empty($post->post_name)) {
                $slug = $post->post_name;
            }
        }
        $src = (int) $participantId . 'q' . referral_signature($participantId);
        return rtrim((string) get_settings_option('home'), '/') . '/' . rawurlencode($slug) . '/?src=' . $src;
    }
}

if (!function_exists('referral_text')) {
    /**
     * Text for the referral blocks in the report and the payment email
     * (resources/lang/referrals.php). An empty translation falls back to English.
     */
    function referral_text(string $key, string $lang = 'en', array $vars = []): string {
        static $table = null;
        if ($table === null) {
            $table = require PROJECT_ROOT . '/api/resources/lang/referrals.php';
        }
        $text = $table[$lang][$key] ?? '';
        if ($text === '') {
            $text = $table['en'][$key] ?? $key;
        }
        foreach ($vars as $name => $value) {
            $text = str_replace('{' . $name . '}', (string) $value, $text);
        }
        return $text;
    }
}

if (!function_exists('signed_request_secret')) {
    /**
     * Secret that signs requests from the site's own pages (X-Mytemp-Token). Plugin 1 creates and
     * owns it (option mytemp_api_request_secret, see mytemp_api_request_secret()); '' until then.
     */
    function signed_request_secret(): string
    {
        return (string) (get_settings_option('mytemp_api_request_secret') ?? '');
    }
}

if (!function_exists('signed_request_verify')) {
    /**
     * Checks an X-Mytemp-Token: "{role}.{user_id}.{participant_id}.{expires}.{signature}", signed by
     * Plugin 1's mytemp_api_request_token(). Returns the actor, or null when the token is malformed,
     * expired or not signed with the shared secret.
     *
     * @return array{role:string,user_id:int,participant_id:int}|null
     */
    function signed_request_verify(string $token): ?array
    {
        $secret = signed_request_secret();
        $parts  = explode('.', $token);
        if ($secret === '' || count($parts) !== 5) {
            return null;
        }
        [$role, $userId, $participantId, $expires, $signature] = $parts;
        if (!in_array($role, ['participant', 'admin'], true) || !ctype_digit($userId) || !ctype_digit($participantId) || !ctype_digit($expires)) {
            return null;
        }
        if ((int) $expires < time()) {
            return null;
        }
        $expected = substr(hash_hmac('sha256', "mytemp-api|{$role}|{$userId}|{$participantId}|{$expires}", $secret), 0, 40);
        if (!hash_equals($expected, $signature)) {
            return null;
        }
        if ($role === 'participant' && (int) $participantId <= 0) {
            return null;
        }
        return ['role' => $role, 'user_id' => (int) $userId, 'participant_id' => (int) $participantId];
    }
}

if (!function_exists('signed_request_can_access_assessment')) {
    /**
     * Whether the signed actor on the request may act on this assessment: admins on any, a
     * participant (logged in or guest) only on their own.
     */
    function signed_request_can_access_assessment($request, $assessment): bool
    {
        $actor = $request->actor ?? null;
        if (empty($actor) || empty($assessment)) {
            return false;
        }
        if ($actor['role'] === 'admin') {
            return true;
        }
        return (int) $assessment->participant_id === (int) $actor['participant_id'];
    }
}

if (!function_exists('followup_link_secret')) {
    /**
     * The secret that signs Mailjet follow-up links. Plugin 1 creates and owns it
     * (option mytemp_followup_link_secret, see mytemp_followup_link_secret()); '' until it exists.
     */
    function followup_link_secret(): string
    {
        return (string) (get_settings_option('mytemp_followup_link_secret') ?? '');
    }
}

if (!function_exists('followup_link_signature')) {
    /** Must match Plugin 1's mytemp_followup_link_signature(). */
    function followup_link_signature($userId, $assessmentId): string
    {
        return substr(hash_hmac('sha256', 'followup|' . (int) $userId . '|' . (int) $assessmentId, followup_link_secret()), 0, 32);
    }
}

if (!function_exists('followup_link_query')) {
    /** Query string of a signed follow-up link: mjuid=…&ftaid=…&mjsig=… */
    function followup_link_query($userId, $assessmentId): string
    {
        return http_build_query([
            'mjuid' => (int) $userId,
            'ftaid' => (int) $assessmentId,
            'mjsig' => followup_link_signature($userId, $assessmentId),
        ]);
    }
}
