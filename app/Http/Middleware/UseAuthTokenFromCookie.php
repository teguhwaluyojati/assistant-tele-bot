<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Illuminate\Support\Facades\Log;

class UseAuthTokenFromCookie
{
    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $cookie = $request->cookie('auth_token', '');
        $token = is_string($cookie) ? rawurldecode($cookie) : '';

        if (!$request->bearerToken() && $token !== '') {
            $request->headers->set('Authorization', 'Bearer ' . $token);
        }

        Log::info('Auth middleware debug', [
            'path' => $request->path(),
            'cookie_present' => $cookie !== '',
            'cookie_has_pipe' => str_contains($token, '|'),
            'bearer_present' => $request->bearerToken() !== null,
            'bearer_has_pipe' => str_contains(
                rawurldecode($request->bearerToken() ?? ''),
                '|'
            ),
        ]);

        $response = $next($request);

        Log::info('Auth middleware response', [
            'path' => $request->path(),
            'status' => $response->getStatusCode(),
        ]);

        return $response;
    }
}
