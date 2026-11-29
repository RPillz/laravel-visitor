<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use RPillz\LaravelVisitor\Http\Middleware\TrackVisit;
use RPillz\LaravelVisitor\Models\VisitorIgnore;
use Symfony\Component\HttpFoundation\Response;

beforeEach(function () {
    config([
        'visitor.block_verified_bots' => [],
        'visitor.block_unverified_bots' => false,
        'visitor.verified_crawlers.enabled' => false,
        'visitor.log_blocks' => false,
        'visitor.rate_limit.enabled' => true,
        'visitor.rate_limit.threshold' => 3,
        'visitor.rate_limit.window' => 1,
        'visitor.rate_limit.auto_block' => true,
        'visitor.rate_limit.action' => 'challenge',
        'visitor.challenge.escalate_after' => 3,
    ]);
    Cache::flush();
});

function softRequest(string $path = 'about', string $ip = '7.7.7.7'): Request
{
    return Request::create('https://example.com/'.$path, 'GET', [], [], [], ['REMOTE_ADDR' => $ip]);
}

/** Runs a request through handle() and terminate() like the kernel does. */
function softCycle(TrackVisit $middleware, Request $request, int $status = 200): Response
{
    $response = $middleware->handle($request, fn () => new Response('page', $status));
    $middleware->terminate($request, $response);

    return $response;
}

it('challenges instead of auto-blocking when the rate limit is crossed', function () {
    $middleware = app(TrackVisit::class);

    for ($i = 0; $i < 3; $i++) {
        expect(softCycle($middleware, softRequest())->getStatusCode())->toBe(200);
    }

    expect(softCycle($middleware, softRequest())->getStatusCode())->toBe(429)
        ->and(VisitorIgnore::count())->toBe(0);
});

it('auto-blocks a client that keeps ignoring the challenge', function () {
    $middleware = app(TrackVisit::class);

    for ($i = 0; $i < 3; $i++) {
        softCycle($middleware, softRequest());
    }

    for ($i = 0; $i < 3; $i++) {
        expect(softCycle($middleware, softRequest())->getStatusCode())->toBe(429);
    }

    expect(VisitorIgnore::where('value', '7.7.7.7')->where('is_automatic', true)->where('is_blocked', true)->exists())->toBeTrue();
});

it('blocks as before when altcha is not configured', function () {
    config(['altcha.hmac_key' => null]);
    $middleware = app(TrackVisit::class);

    for ($i = 0; $i < 4; $i++) {
        softCycle($middleware, softRequest());
    }

    expect(VisitorIgnore::where('value', '7.7.7.7')->where('is_blocked', true)->exists())->toBeTrue();
});

it('challenges instead of auto-blocking for repeated 404s', function () {
    config([
        'visitor.rate_limit.enabled' => false,
        'visitor.probe_404' => ['threshold' => 2, 'window' => 5, 'action' => 'challenge'],
    ]);
    $middleware = app(TrackVisit::class);

    foreach (['missing-a', 'missing-b', 'missing-c'] as $path) {
        softCycle($middleware, softRequest($path), 404);
    }

    expect(VisitorIgnore::count())->toBe(0)
        ->and(softCycle($middleware, softRequest())->getStatusCode())->toBe(429);
});
