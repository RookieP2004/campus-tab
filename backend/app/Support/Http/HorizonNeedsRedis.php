<?php

namespace App\Support\Http;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The Horizon dashboard (/horizon) reads the Redis queue. When the queue runs
 * on MongoDB instead (the no-Docker demo setup, QUEUE_CONNECTION=mongodb),
 * there is nothing for it to show and it would fail on Redis, so this page
 * says where the jobs are instead. With the Redis queue (Docker), Horizon
 * works as before.
 */
class HorizonNeedsRedis
{
    public function handle(Request $request, Closure $next): Response
    {
        if (config('queue.default') === 'redis') {
            return $next($request);
        }

        $html = '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>Queue dashboard</title>'
            .'<meta name="viewport" content="width=device-width, initial-scale=1"></head>'
            .'<body style="font-family:system-ui,sans-serif;max-width:40rem;margin:3rem auto;padding:0 1rem;line-height:1.5;color:#0f172a;background:#fff">'
            .'<h1 style="font-size:1.4rem">The queue dashboard needs Redis</h1>'
            .'<p>This server runs its queue on MongoDB (<code>QUEUE_CONNECTION='.e((string) config('queue.default')).'</code>), so Horizon has nothing to show.</p>'
            .'<p>Jobs are worked by the <strong>queue worker</strong> window (<code>php artisan queue:work</code>). Failed jobs are listed with <code>php artisan queue:failed</code>.</p>'
            .'</body></html>';

        return response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8']);
    }
}
