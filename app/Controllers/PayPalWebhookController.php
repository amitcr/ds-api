<?php
namespace App\Controllers;

use App\Core\Logger;
use App\Core\Response;
use App\Services\PayPalPayoutsService;
use App\Services\RefundService;
use Throwable;

/**
 * POST /api/v1/webhooks/paypal. No login: PayPal is the caller, and its signature is checked with
 * PayPal (the webhook ID for the active mode is in Plugin 2's settings, the app credentials in
 * Plugin 1's).
 *
 * DS handles refunds and reversals of PayPal Express / Venmo assessment payments only
 * (PAYMENT.CAPTURE.REFUNDED / REVERSED). Payout events are added with the PayPal payouts port.
 */
class PayPalWebhookController
{
    public function handle($request)
    {
        $raw     = (string) $request->raw;
        $headers = (array) $request->headers;
        $event   = json_decode($raw, true);

        if (!is_array($event) || empty($headers['Paypal-Transmission-Sig'])) {
            Response::json(['error' => 'Not a PayPal webhook.'], 400);
        }

        $paypal = new PayPalPayoutsService();

        if ($paypal->webhookId() === '') {
            Logger::warning('PayPal webhook received, but no webhook ID is saved for the active mode.');
            Response::json(['error' => 'Webhook not configured.'], 503);
        }

        try {
            if (!$paypal->verifyWebhook($headers, $raw)) {
                Logger::warning('PayPal webhook refused: the signature did not verify.');
                Response::json(['error' => 'Invalid signature.'], 400);
            }

            if (str_starts_with((string) ($event['event_type'] ?? ''), 'PAYMENT.CAPTURE.')) {
                [$status, $body] = (new RefundService())->handlePayPalCaptureEvent($event, $paypal);
                Response::json($body, $status);
            }

            Response::json(['result' => 'ignored'], 200);
        } catch (Throwable $e) {
            Logger::warning('PayPal webhook failed: ' . $e->getMessage());
            Response::json(['error' => 'Could not process the event.'], 500);
        }
    }
}
