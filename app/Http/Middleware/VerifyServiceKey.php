<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards /api/v1/service/* for the CompanyOS hub.
 * Accepts the key as "X-Service-Key: <key>" or "Authorization: Bearer <key>".
 *
 *   service.key         read-only endpoints  -> COMPANYOS_SERVICE_KEY
 *   service.key:action  endpoints that change data (approved agent actions) -> COMPANYOS_ACTION_KEY
 *
 * The two keys are separate so a leaked read key can never change CRM data.
 */
class VerifyServiceKey
{
    public function handle(Request $request, Closure $next, string $scope = 'read'): Response
    {
        $isAction = $scope === 'action';
        $expected = (string) config($isAction ? 'services.companyos.action_key' : 'services.companyos.service_key');

        if ($expected === '') {
            return response()->json(['error' => [
                'code' => 'SERVICE_KEY_NOT_CONFIGURED',
                'message' => $isAction ? 'Action key is not configured on the server.' : 'Service key is not configured on the server.',
            ]], 503);
        }

        $provided = $request->header('X-Service-Key');
        if (! is_string($provided) || $provided === '') {
            $auth = (string) $request->header('Authorization', '');
            $provided = preg_match('/^Bearer\s+(.+)$/i', trim($auth), $m) ? trim($m[1]) : null;
        }

        if (! is_string($provided) || ! hash_equals($expected, trim($provided))) {
            return response()->json(['error' => ['code' => 'UNAUTHORIZED', 'message' => 'Invalid or missing service key.']], 401);
        }

        return $next($request);
    }
}
