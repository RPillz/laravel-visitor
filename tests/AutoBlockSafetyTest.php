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
        'visitor.rate_limit.auto_block' => true,
        'visitor.probe_block_duration' => 60,
    ]);
    Cache::flush();
});

function safetyRequest(string $ip = '8.8.4.4'): Request
{
    return Request::create('https://example.com/about', 'GET', [], [], [], ['REMOTE_ADDR' => $ip]);
}

it('keeps a manual block manual and permanent while the client keeps retrying', function () {
    VisitorIgnore::create(['type' => 'ip', 'value' => '8.8.4.4', 'is_blocked' => true, 'is_automatic' => false]);
    Cache::flush();
    $middleware = app(TrackVisit::class);

    for ($i = 0; $i < 6; $i++) {
        $request = safetyRequest();
        $response = $middleware->handle($request, fn () => new Response('OK', 200));
        $middleware->terminate($request, $response);

        expect($response->getStatusCode())->toBe(403);
    }

    // Even counted directly (no handle()), the limiter must not rewrite the manual row.
    for ($i = 0; $i < 6; $i++) {
        $middleware->terminate(safetyRequest(), new Response('OK', 200));
    }

    $entry = VisitorIgnore::where('value', '8.8.4.4')->sole();
    expect($entry->is_automatic)->toBeFalse()
        ->and($entry->expires_at)->toBeNull();
});

it('never turns an ignore-only IP into a block', function () {
    VisitorIgnore::create(['type' => 'ip', 'value' => '8.8.4.4', 'is_blocked' => false]);
    Cache::flush();
    $middleware = app(TrackVisit::class);

    for ($i = 0; $i < 6; $i++) {
        $middleware->terminate(safetyRequest(), new Response('OK', 200));
    }

    expect(VisitorIgnore::where('value', '8.8.4.4')->sole()->is_blocked)->toBeFalse();
});

it('replaces an expired manual entry with an automatic block', function () {
    VisitorIgnore::create(['type' => 'ip', 'value' => '8.8.4.4', 'is_blocked' => true, 'is_automatic' => false, 'expires_at' => now()->subDay()]);
    Cache::flush();
    $middleware = app(TrackVisit::class);

    for ($i = 0; $i < 4; $i++) {
        $middleware->terminate(safetyRequest(), new Response('OK', 200));
    }

    $entry = VisitorIgnore::where('value', '8.8.4.4')->sole();
    expect($entry->is_automatic)->toBeTrue()
        ->and($entry->expires_at->isFuture())->toBeTrue();
});
