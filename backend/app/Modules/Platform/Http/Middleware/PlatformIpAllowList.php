<?php

namespace App\Modules\Platform\Http\Middleware;

use App\Modules\Audit\Domain\PlatformAuditRecorder;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Global middleware, the last one before routing: the platform API
 * (/api/v1/platform/*) answers only the addresses in PLATFORM_ALLOWED_IPS
 * (IP addresses or CIDR ranges; empty allows all). Any other address gets
 * exactly the 404 of a route that does not exist (same body, same headers),
 * before any route, sign-in or controller runs, so nothing shows that a
 * console is there.
 *
 * Each refused attempt is written to the platform audit log
 * (console.ip_refused), at most once a minute per address, so a scan cannot
 * flood the log. Behind a load balancer the address comes from TrustProxies.
 */
class PlatformIpAllowList
{
    public function __construct(private readonly PlatformAuditRecorder $audit) {}

    public function handle(Request $request, Closure $next): Response
    {
        $allowed = (array) config('identity.platform.allowed_ips', []);

        if ($allowed === [] || ! self::isPlatformPath($request)) {
            return $next($request);
        }

        $ip = (string) $request->ip();

        if ($ip !== '' && IpUtils::checkIp($ip, $allowed)) {
            return $next($request);
        }

        if (Cache::add('platform-ip-refused:'.sha1($ip), true, now()->addMinute())) {
            $this->audit->record('console.ip_refused', null, meta: [
                'method' => $request->method(),
                'path' => mb_substr('/'.ltrim($request->path(), '/'), 0, 200),
            ]);
        }

        // Word for word what the router says for a route that does not exist.
        throw new NotFoundHttpException(sprintf('The route %s could not be found.', $request->path()));
    }

    public static function isPlatformPath(Request $request): bool
    {
        return $request->is('api/v1/platform', 'api/v1/platform/*');
    }
}
