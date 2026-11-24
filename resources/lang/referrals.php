<?php
/**
 * Text for the "share with others" blocks at the end of the PDF report (template-report-{lang}.php)
 * and in the payment email (mail/assessment-payment-notification.php). See referral_text().
 *
 * Placeholders: {price} what a referred visitor pays, {discount} the saving off the regular price.
 * An empty string falls back to English.
 *
 * The Japanese text was written for the release and should be reviewed by a native speaker.
 */
return [
    'en' => [
        'report_heading' => 'Invite others to take the Assessment at a Discount!',
        'report_body'    => "As a thank you and token of our appreciation, we're excited to offer you a special link to share with your friends, loved ones, and co-workers. Using your exclusive link, they can access the same comprehensive assessment and receive their Personal Report for just {price}, a {discount} discount off the regular price!",
        'email_heading'  => 'Share with Others',
        'email_body'     => "As a token of our appreciation, we're excited to offer you a special link to share. Your friends, loved ones, and co-workers can access our comprehensive online personality assessment and receive their Personal Report, for just {price} - a {discount} discount off the regular price!",
        'link_label'     => 'Click below to get your exclusive link:',
    ],

    'ja' => [
        'report_heading' => 'ご友人やご家族を割引価格でアセスメントにご招待ください！',
        'report_body'    => '日頃の感謝の気持ちを込めて、ご友人やご家族、同僚の方々と共有できる特別なリンクをご用意しました。この専用リンクから、同じ総合的なアセスメントを受けて、パーソナルレポートをわずか{price}（通常価格から{discount}割引）で受け取ることができます。',
        'email_heading'  => '他の方とシェアする',
        'email_body'     => '感謝の気持ちを込めて、共有できる特別なリンクをご用意しました。ご友人やご家族、同僚の方々が、総合的なオンライン性格アセスメントを受けて、パーソナルレポートをわずか{price}（通常価格から{discount}割引）で受け取ることができます。',
        'link_label'     => '下のリンクから専用リンクを取得してください：',
    ],
];
