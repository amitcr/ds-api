<?php
namespace App\Middleware;

use App\Core\Response;

/**
 * Requests from the site's own pages: the assessment funnel (logged-in participants and guests)
 * and wp-admin. They carry an X-Mytemp-Token header issued by Plugin 1
 * (mytemp_api_request_token()): role, user, participant and expiry, signed with the shared secret
 * in the mytemp_api_request_secret option.
 *
 * A valid token is attached as $request->actor = ['role', 'user_id', 'participant_id']. Controllers
 * then check that the record belongs to the actor (signed_request_can_access_assessment()):
 * an admin token may act on any assessment, a participant token only on its own.
 */
class SignedRequestMiddleware implements MiddlewareInterface
{
    public function handle($request)
    {
        $token = (string) ($request->headers['X-Mytemp-Token'] ?? '');
        $actor = $token !== '' ? signed_request_verify($token) : null;

        if (empty($actor)) {
            Response::json(['status' => 401, 'message' => 'Your session has expired. Please reload the page and try again.'], 401);
        }

        $request->actor = $actor;
    }
}
