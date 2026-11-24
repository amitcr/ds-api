<?php
/**
 * Text for emailed report links: the download/renew pages (ReportDownloadController +
 * views/report-link-page.php) and the link-renewed email (views/mail/report-link-renewed.php).
 *
 * One entry per language. An empty string falls back to English (see report_link_text()).
 * Placeholders: {days} link lifetime in days, {email} masked address, {report} report label,
 * {name} participant name.
 *
 * TODO (before release): the Japanese ('ja') entries are still empty.
 */
return [
    'en' => [
        // Pages
        'invalid_title'     => 'Link not valid',
        'invalid_message'   => 'This report link is not valid. Please log in to download your report.',
        'expired_title'     => 'This link has expired',
        'expired_message'   => 'Report links work for {days} days. We can email a new link to {email}, the address this link was sent to.',
        'gone_title'        => 'Report not available',
        'gone_message'      => 'This report is no longer available. Please log in to see your reports.',
        'held_title'        => 'Report not available yet',
        'held_message'      => 'Your DISC assessment has been completed and the results have been provided to the individual who asked you to complete the assessment. Please contact them if you have any questions.',
        'not_ready_title'   => 'Report not ready',
        'not_ready_message' => 'This report is not ready yet. Please try again in a few minutes.',
        'valid_title'       => 'Your link still works',
        'valid_message'     => 'This link has not expired yet.',
        'sent_title'        => 'New link sent',
        'sent_message'      => 'We have emailed a new report link to {email}. It works for {days} days.',
        'recent_title'      => 'New link already sent',
        'recent_message'    => 'A new report link was emailed to {email} a few minutes ago. Please check your inbox and spam folder.',
        'limit_title'       => 'Too many requests',
        'limit_message'     => 'Several new links were already sent to {email} today. Please use the latest email, or log in to download your report.',
        'failed_title'      => 'Something went wrong',
        'failed_message'    => 'We could not send a new link right now. Please try again later, or log in to download your report.',
        'button_renew'      => 'Email me a new link',
        'button_download'   => 'Download report',
        'button_login'      => 'Log in',

        // Link-renewed email
        'email_subject'     => 'Your new DISC Strengths report link',
        'email_title'       => 'Your new report link',
        'email_preheader'   => 'Here is your new report download link.',
        'email_hello'       => 'Hello',
        'email_intro'       => 'You asked for a new link to the DISC Strengths {report} of {name}.',
        'email_days'        => 'The link below works for {days} days. After that, open it again to ask for a new one.',
        'email_button'      => 'Download',
        'email_ignore'      => 'If you did not ask for this link, you can ignore this email.',
        'email_questions'   => 'If you have questions, please visit us online at',
        'label_personal'    => 'Personal Report',
        'label_manager'     => 'Manager Report',
    ],

    'ja' => [
        'invalid_title'     => '',
        'invalid_message'   => '',
        'expired_title'     => '',
        'expired_message'   => '',
        'gone_title'        => '',
        'gone_message'      => '',
        'held_title'        => '',
        'held_message'      => '',
        'not_ready_title'   => '',
        'not_ready_message' => '',
        'valid_title'       => '',
        'valid_message'     => '',
        'sent_title'        => '',
        'sent_message'      => '',
        'recent_title'      => '',
        'recent_message'    => '',
        'limit_title'       => '',
        'limit_message'     => '',
        'failed_title'      => '',
        'failed_message'    => '',
        'button_renew'      => '',
        'button_download'   => '',
        'button_login'      => '',

        'email_subject'     => '',
        'email_title'       => '',
        'email_preheader'   => '',
        'email_hello'       => '',
        'email_intro'       => '',
        'email_days'        => '',
        'email_button'      => '',
        'email_ignore'      => '',
        'email_questions'   => '',
        'label_personal'    => '',
        'label_manager'     => '',
    ],
];
