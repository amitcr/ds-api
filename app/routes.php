<?php
// app/routes.php
use App\Controllers\HealthController;
use App\Middleware\CorsMiddleware;
use App\Middleware\RateLimitMiddleware;
use App\Middleware\SignedRequestMiddleware;

use App\Controllers\AssessmentController;
use App\Controllers\ReportDownloadController;
use App\Controllers\StripeWebhookController;
use App\Controllers\PayPalWebhookController;

use App\Controllers\ScoringEngine\SelfAssessmentResponseController;
use App\Controllers\ScoringEngine\NeedsAssessmentCompleteController;

/**
 * Only routes something calls are registered. Removed (no caller; their controllers are kept):
 * /users/{id}, /protected/secret, /auth/*, the assessments list/show/create/delete and /validate,
 * /jobs, /participants, /participant-sessions, /scoring-engine/participants,
 * /scoring-engine/participant-sessions, and the self-assessment-responses list/show/update/delete.
 * A route added back must be protected: SignedRequestMiddleware (the site's own pages) or
 * JwtMiddleware.
 */
$router->group(['prefix' => '/v1', 'middleware' => [CorsMiddleware::class]], function($r) {
    // GET /api/v1/health
    $r->get('/health', [HealthController::class, 'index'], [RateLimitMiddleware::class]);

    // Emailed report links: no login, the token in the link is checked.
    $r->get('/reports/download', [ReportDownloadController::class, 'download'], [RateLimitMiddleware::class]);
    $r->post('/reports/renew', [ReportDownloadController::class, 'renew'], [RateLimitMiddleware::class]);

    // Stripe webhook (refunds, disputes): no login, the signature is checked.
    $r->post('/webhooks/stripe', [StripeWebhookController::class, 'handle'], [RateLimitMiddleware::class]);

    // PayPal webhook (refunds, payout results): no login, the signature is checked with PayPal.
    $r->post('/webhooks/paypal', [PayPalWebhookController::class, 'handle'], [RateLimitMiddleware::class]);

    // Requests from the site's own pages (assessment funnel: logged-in participants and guests;
    // wp-admin): X-Mytemp-Token signed by Plugin 1. Each controller checks the record belongs to
    // the actor (admins: any assessment; participants: their own).
    $r->group(['middleware' => [SignedRequestMiddleware::class]], function($r) {
        // Update an assessment (any of its columns).
        $r->put('/assessments/{id}', [AssessmentController::class, 'update']);

        // Save one self-assessment answer (upsert).
        $r->post('/scoring-engine/self-assessment-responses', [SelfAssessmentResponseController::class, 'store']);

        // Save the needs-assessment choices and complete the session.
        $r->post('/scoring-engine/needs-assessment-complete', [NeedsAssessmentCompleteController::class, 'complete']);
    });
});

/**
 * API v2 group example (future)
 */
$router->group(['prefix' => '/v2', 'middleware' => [CorsMiddleware::class]], function($r){
    $r->get('/health', [HealthController::class, 'index']);
});
