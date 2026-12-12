<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $canonicalHost = parse_url((string) config('app.url'), PHP_URL_HOST);

        if (config('security.enforce_canonical_host')
            && is_string($canonicalHost)
            && $canonicalHost !== ''
            && ! hash_equals(mb_strtolower($canonicalHost), mb_strtolower($request->getHost()))) {
            abort(421, 'Invalid request host.');
        }

        if (config('security.enforce_https') && ! $request->isSecure()) {
            $target = 'https://'.($canonicalHost ?: $request->getHost()).$request->getRequestUri();

            return redirect()->away($target, 301);
        }

        $response = $next($request);

        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('Permissions-Policy', 'camera=(self), geolocation=(), microphone=()');
        if (config('security.csp_enabled')) {
            $response->headers->set('Content-Security-Policy', (string) config('security.content_security_policy'));
        }

        if ($request->isSecure()) {
            $response->headers->set(
                'Strict-Transport-Security',
                'max-age='.(int) config('security.hsts_max_age').'; includeSubDomains',
            );
        }

        return $response;
    }
}
