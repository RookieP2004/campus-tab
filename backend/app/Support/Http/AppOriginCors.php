<?php

namespace App\Support\Http;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Which browser origins may call which part of the API. Runs before
 * Laravel's own CORS (config/cors.php).
 *
 *  - The platform API (/api/v1/platform/*) answers only the console's
 *    origin (CONSOLE_URL), with credentials (its session cookie). Every
 *    other origin, the school web app and the apps included, gets no CORS
 *    headers, so a browser refuses the call. Preflights for these paths are
 *    answered here and never reach Laravel's CORS.
 *  - Every other API path: the school web app's origin (FRONTEND_URL) keeps
 *    Laravel's credentialed CORS; the console's origin is not in that list.
 *  - The Android, iOS, Windows and macOS apps (Phase 9) load the school app
 *    from a local origin (https://localhost, capacitor://localhost,
 *    http://tauri.localhost, tauri://localhost) and call the school API with
 *    a bearer token kept in memory. These origins are allowed WITHOUT
 *    credentials: a browser never sends the session cookie for them, so a
 *    page that happens to run on https://localhost on someone's computer
 *    cannot use their web session. They never reach the platform API.
 */
class AppOriginCors
{
    private const APP_ALLOW_HEADERS = 'Authorization, Content-Type, Accept, Accept-Language, Idempotency-Key, If-Match, X-Background-Request';

    /** The console sends its session cookie, so it also sends the CSRF header. */
    private const CONSOLE_ALLOW_HEADERS = 'Content-Type, Accept, Accept-Language, Idempotency-Key, If-Match, X-Background-Request, X-XSRF-TOKEN, X-Requested-With';

    private const EXPOSE_HEADERS = 'ETag, Content-Disposition, X-Licence-State, Idempotent-Replayed';

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is('api/v1/platform', 'api/v1/platform/*')) {
            return $this->platform($request, $next);
        }

        $origin = (string) $request->headers->get('Origin', '');
        if ($origin === '' || ! $request->is('api/*') || ! in_array($origin, self::origins(), true)) {
            return $next($request);
        }

        $response = self::isPreflight($request) ? response('', 204) : $next($request);

        $response->headers->set('Access-Control-Allow-Origin', $origin);
        $response->headers->remove('Access-Control-Allow-Credentials');
        self::varyOnOrigin($response);
        if ($request->isMethod('OPTIONS')) {
            $response->headers->set('Access-Control-Allow-Methods', 'GET, POST, PUT, PATCH, DELETE');
            $response->headers->set('Access-Control-Allow-Headers', self::APP_ALLOW_HEADERS);
            $response->headers->set('Access-Control-Max-Age', '600');
        }
        $response->headers->set('Access-Control-Expose-Headers', self::EXPOSE_HEADERS);

        return $response;
    }

    /** The platform API: the console's origin only, with credentials. */
    private function platform(Request $request, Closure $next): Response
    {
        $origin = (string) $request->headers->get('Origin', '');
        $allowed = $origin !== '' && $origin === self::consoleOrigin();

        $response = self::isPreflight($request) ? response('', 204) : $next($request);

        foreach (['Allow-Origin', 'Allow-Credentials', 'Allow-Methods', 'Allow-Headers', 'Max-Age', 'Expose-Headers'] as $name) {
            $response->headers->remove('Access-Control-'.$name);
        }
        self::varyOnOrigin($response);

        if (! $allowed) {
            return $response;
        }

        $response->headers->set('Access-Control-Allow-Origin', $origin);
        $response->headers->set('Access-Control-Allow-Credentials', 'true');
        if ($request->isMethod('OPTIONS')) {
            $response->headers->set('Access-Control-Allow-Methods', 'GET, POST, PUT, PATCH, DELETE');
            $response->headers->set('Access-Control-Allow-Headers', self::CONSOLE_ALLOW_HEADERS);
            $response->headers->set('Access-Control-Max-Age', '600');
        }
        $response->headers->set('Access-Control-Expose-Headers', self::EXPOSE_HEADERS);

        return $response;
    }

    /**
     * The apps' local web-view origins (school API only, no credentials).
     *
     * @return list<string>
     */
    public static function origins(): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) config('cors.app_origins', '')))));
    }

    /** The console's origin (scheme, host and port of CONSOLE_URL). */
    public static function consoleOrigin(): string
    {
        $parts = parse_url((string) config('identity.console_url', ''));
        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host'])) {
            return '';
        }

        return $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
    }

    private static function isPreflight(Request $request): bool
    {
        return $request->isMethod('OPTIONS') && $request->headers->has('Access-Control-Request-Method');
    }

    private static function varyOnOrigin(Response $response): void
    {
        $vary = array_filter(array_map('trim', explode(',', (string) $response->headers->get('Vary', ''))));
        if (! in_array('Origin', $vary, true)) {
            $vary[] = 'Origin';
        }
        $response->headers->set('Vary', implode(', ', $vary));
    }
}
