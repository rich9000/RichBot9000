<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

class RejectReadOnlyTokenWrites
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->user()?->currentAccessToken();
        if (! $token instanceof PersonalAccessToken && $request->bearerToken()) {
            $token = PersonalAccessToken::findToken($request->bearerToken());
        }
        if (! $token instanceof PersonalAccessToken) {
            return $next($request);
        }

        $abilities = $token->abilities ?? [];
        $readOnly = in_array('api:read', $abilities, true)
            && ! in_array('*', $abilities, true)
            && ! in_array('api:write', $abilities, true);

        if ($readOnly && ! in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return response()->json([
                'message' => 'This token is read-only.',
            ], 403);
        }

        return $next($request);
    }
}
