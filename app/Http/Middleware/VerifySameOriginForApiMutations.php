<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Laravel\Sanctum\PersonalAccessToken;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;

class VerifySameOriginForApiMutations
{
    /**
     * Require browser-origin validation before an API mutation can use a cookie token.
     * Explicit Bearer-token clients and Telegram's independently authenticated webhook
     * are not browser-cookie authentication flows.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($this->isSafeMethod($request)
            || $request->is('api/webhook')) {
            return $next($request);
        }

        if (! $this->hasSameOrigin($request)
            && ! $this->usesAuthenticatedExplicitBearer($request)) {
            return response()->json(['message' => 'Untrusted request origin.'], 403);
        }

        return $next($request);
    }

    private function isSafeMethod(Request $request): bool
    {
        return in_array($request->getMethod(), ['GET', 'HEAD', 'OPTIONS'], true);
    }

    private function usesAuthenticatedExplicitBearer(Request $request): bool
    {
        $bearerToken = $request->bearerToken();
        $route = $request->route();

        if ($bearerToken === null || $bearerToken === '' || $route === null) {
            return false;
        }

        foreach ($route->gatherMiddleware() as $middleware) {
            if (! is_string($middleware)) {
                continue;
            }

            if ($middleware === 'auth:sanctum') {
                $user = Auth::guard('sanctum')->user();
                $accessToken = $user && method_exists($user, 'currentAccessToken')
                    ? $user->currentAccessToken()
                    : null;
                $tokenModel = Sanctum::$personalAccessTokenModel ?: PersonalAccessToken::class;

                return $accessToken instanceof $tokenModel;
            }

            if (str_starts_with($middleware, 'bearer.token:')) {
                $configKey = substr($middleware, strlen('bearer.token:'));
                $expectedToken = (string) config($configKey, '');

                return $expectedToken !== '' && hash_equals($expectedToken, $bearerToken);
            }
        }

        return false;
    }

    private function hasSameOrigin(Request $request): bool
    {
        $requestOrigin = $this->normalizeOrigin($request->getSchemeAndHttpHost());
        $originHeader = $request->headers->get('Origin');
        $refererHeader = $request->headers->get('Referer');

        if ($requestOrigin === null || ($originHeader === null && $refererHeader === null)) {
            return false;
        }

        if ($originHeader !== null) {
            $origin = $this->normalizeOrigin($originHeader, true);

            if ($origin === null || ! hash_equals($requestOrigin, $origin)) {
                return false;
            }
        }

        if ($refererHeader !== null) {
            $refererOrigin = $this->normalizeOrigin($refererHeader);

            if ($refererOrigin === null || ! hash_equals($requestOrigin, $refererOrigin)) {
                return false;
            }
        }

        return true;
    }

    private function normalizeOrigin(string $url, bool $originHeader = false): ?string
    {
        $url = trim($url);

        if ($url === '' || preg_match('/[\x00-\x20\x7f]/', $url)) {
            return null;
        }

        $parts = parse_url($url);

        if (! is_array($parts)
            || empty($parts['scheme'])
            || empty($parts['host'])
            || isset($parts['user'])
            || isset($parts['pass'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);

        if (! in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        if ($originHeader
            && ((isset($parts['path']) && $parts['path'] !== '')
                || isset($parts['query'])
                || isset($parts['fragment']))) {
            return null;
        }

        if (isset($parts['fragment'])) {
            return null;
        }

        $host = strtolower($parts['host']);

        if ($host === '') {
            return null;
        }

        $port = $parts['port'] ?? null;

        if ($port !== null && ($port < 1 || $port > 65535)) {
            return null;
        }

        if (($scheme === 'http' && $port === 80)
            || ($scheme === 'https' && $port === 443)) {
            $port = null;
        }

        return $scheme.'://'.$host.($port === null ? '' : ':'.$port);
    }
}
