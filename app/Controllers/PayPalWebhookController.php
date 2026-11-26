<?php
namespace App\Controllers;

use App\Core\Response;
use App\Services\PayoutResultService;

/**
 * POST /api/v1/webhooks/paypal. No login: PayPal is the caller, and its signature is checked with
 * PayPal (webhook ID for the active mode in Plugin 2's settings, app credentials in Plugin 1's).
 *
 * PayoutResultService::handleWebhook() verifies the event, then applies payout results
 * (PAYMENT.PAYOUTS*) and sends refunds / reversals of PayPal Express / Venmo payments
 * (PAYMENT.CAPTURE.*) to RefundService.
 */
class PayPalWebhookController
{
    public function handle($request)
    {
        [$status, $body] = (new PayoutResultService())->handleWebhook((string) $request->raw, (array) $request->headers);

        Response::json($body, $status);
    }
}
