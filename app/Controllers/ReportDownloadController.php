<?php
namespace App\Controllers;

use App\Models\AssessmentModel;
use App\Services\ReportFileService;
use App\Services\ReportLinkService;
use App\Core\Logger;

/**
 * Emailed report links. No login: the token in the link is the access check.
 *
 * GET  /api/v1/reports/download?t={token}  valid link → the PDF; expired → "Email me a new link" page
 * POST /api/v1/reports/renew  (t)          sends a new link to the recipient of the expired one
 *
 * Emails and pages use the neutral addresses /report/{token} and /report/renew; the root .htaccess
 * rewrites them to api/public/report.php, which points the router here.
 *
 * Page text comes from resources/lang/report-links.php in the assessment's report language
 * (get_assessment_report_lang()); an unknown link has no assessment, so it is shown in English.
 *
 * Logged-in downloads (dashboards, wp-admin) go through WordPress instead: mytemp_handle_report_download().
 */
class ReportDownloadController
{
    /** Language of the page being rendered. */
    private string $lang = 'en';

    public function download($request)
    {
        $token = (string) ($request->query['t'] ?? '');
        $link  = ReportLinkService::find($token);

        if (empty($link)) {
            $this->page('invalid', [], ['login' => true], 404);
        }

        $this->lang = get_assessment_report_lang($link->assessment_id);

        if (ReportLinkService::isExpired($link)) {
            $this->page('expired', [
                'days'  => ReportLinkService::LINK_DAYS,
                'email' => ReportLinkService::maskEmail((string) $link->recipient_email),
            ], ['renew' => $token, 'login' => true], 410);
        }

        $assessment = AssessmentModel::find($link->assessment_id);
        if (empty($assessment) || $assessment->assessment_status !== 'finished') {
            $this->page('gone', [], ['login' => true], 404);
        }

        if ($link->recipient_role === 'participant' && ReportLinkService::isHeldForParticipant($assessment)) {
            $this->page('held', [], [], 403);
        }

        $path = ReportFileService::releasedPath($assessment, (string) $link->report_type);
        if ($path === '' || !is_file($path)) {
            $this->page('not_ready', [], ['login' => true], 404);
        }

        ReportLinkService::markUsed($link);
        $this->sendFile($path);
    }

    public function renew($request)
    {
        $token = (string) ($request->body['t'] ?? '');
        $link  = ReportLinkService::find($token);

        if (empty($link)) {
            $this->page('invalid', [], ['login' => true], 404);
        }

        $this->lang = get_assessment_report_lang($link->assessment_id);

        // Still valid: no new link needed.
        if (!ReportLinkService::isExpired($link)) {
            $this->page('valid', [], ['download' => ReportLinkService::url($token)]);
        }

        $result = ReportLinkService::renew($link);
        $vars   = ['email' => ReportLinkService::maskEmail($result['email']), 'days' => ReportLinkService::LINK_DAYS];

        switch ($result['status']) {
            case 'sent':
                $this->page('sent', $vars);
            case 'recent':
                $this->page('recent', $vars);
            case 'limit':
                $this->page('limit', $vars, ['login' => true], 429);
            default:
                Logger::info('Report link renewal failed for link ' . $link->link_id);
                $this->page('failed', $vars, ['login' => true], 500);
        }
    }

    /**
     * Stream a PDF as a download. Its file name is the stored report name.
     */
    private function sendFile(string $path): void
    {
        $name  = basename($path);
        $ascii = preg_replace('/[^A-Za-z0-9._-]+/', '-', $name);

        while (ob_get_level() > 0) {
            ob_end_clean();
        }

        http_response_code(200);
        header('Content-Type: application/pdf');
        header('Content-Disposition: attachment; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($name));
        header('Content-Length: ' . filesize($path));
        header('Cache-Control: private, no-store, max-age=0');
        header('X-Robots-Tag: noindex, nofollow');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
        readfile($path);
        exit;
    }

    /**
     * Render a small HTML page and stop.
     *
     * @param string $key     Message key in resources/lang/report-links.php ({key}_title, {key}_message).
     * @param array  $vars    Placeholder values for the message.
     * @param array  $actions renew => token (shows the "Email me a new link" button),
     *                        download => url, login => bool
     */
    private function page(string $key, array $vars = [], array $actions = [], int $status = 200): void
    {
        $lang     = $this->lang;
        $title    = report_link_text($key . '_title', $lang, $vars);
        $message  = report_link_text($key . '_message', $lang, $vars);
        $buttons  = [
            'renew'    => report_link_text('button_renew', $lang),
            'download' => report_link_text('button_download', $lang),
            'login'    => report_link_text('button_login', $lang),
        ];

        $home     = rtrim((string) get_settings_option('home'), '/');
        $loginUrl = $home . '/?mytemp_report_access=1';
        $renewUrl = $home . '/report/renew';
        $logo     = (string) get_app_option('app_logo');
        $siteName = (string) get_settings_option('blogname');

        http_response_code($status);
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: private, no-store, max-age=0');
        header('X-Robots-Tag: noindex, nofollow');
        header('Referrer-Policy: no-referrer');

        include PROJECT_ROOT . '/api/resources/views/report-link-page.php';
        exit;
    }
}
