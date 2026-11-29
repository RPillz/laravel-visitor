<?php

use Illuminate\Auth\GenericUser;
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
        'visitor.probe_404' => ['threshold' => 2, 'window' => 5],
        'visitor.rate_limit.enabled' => true,
        'visitor.rate_limit.threshold' => 3,
        'visitor.rate_limit.window' => 1,
        'visitor.rate_limit.auto_block' => true,
    ]);
    Cache::flush();
});

function exemptionRequest(string $path, string $ip = '40.0.0.1'): Request
{
    return Request::create('https://example.com/'.$path, 'GET', [], [], [], ['REMOTE_ADDR' => $ip]);
}

it('never auto-blocks a logged-in user for 404s', function () {
    $this->actingAs(new GenericUser(['id' => 1]));
    $middleware = app(TrackVisit::class);

    foreach (['missing-a', 'missing-b', 'missing-c', 'missing-d'] as $path) {
        $middleware->terminate(exemptionRequest($path), new Response('Not Found', 404));
    }

    expect(VisitorIgnore::count())->toBe(0);

    $response = $middleware->handle(exemptionRequest('about'), fn () => new Response('OK', 200));
    expect($response->getStatusCode())->toBe(200);
});

it('never rate-limits a logged-in user', function () {
    $this->actingAs(new GenericUser(['id' => 1]));
    $middleware = app(TrackVisit::class);

    for ($i = 0; $i < 10; $i++) {
        $middleware->terminate(exemptionRequest('admin/email-messages/1/edit'), new Response('OK', 200));
    }

    $response = $middleware->handle(exemptionRequest('admin/email-messages/1/edit'), fn () => new Response('OK', 200));

    expect($response->getStatusCode())->toBe(200)
        ->and(VisitorIgnore::count())->toBe(0);
});

it('still applies persistent blocks to a logged-in user', function () {
    VisitorIgnore::create(['type' => 'ip', 'value' => '40.0.0.2', 'is_blocked' => true, 'is_automatic' => false]);
    Cache::flush();
    $this->actingAs(new GenericUser(['id' => 1]));

    $response = app(TrackVisit::class)->handle(exemptionRequest('about', '40.0.0.2'), fn () => new Response('OK', 200));

    expect($response->getStatusCode())->toBe(403);
});

it('auto-blocks logged-in users when exempt_authenticated is false', function () {
    config(['visitor.exempt_authenticated' => false]);
    $this->actingAs(new GenericUser(['id' => 1]));
    $middleware = app(TrackVisit::class);

    foreach (['missing-a', 'missing-b'] as $path) {
        $middleware->terminate(exemptionRequest($path), new Response('Not Found', 404));
    }

    expect(VisitorIgnore::where('type', 'ip')->where('value', '40.0.0.1')->exists())->toBeTrue();
});

it('still auto-blocks guests for 404s', function () {
    $middleware = app(TrackVisit::class);

    foreach (['missing-a', 'missing-b'] as $path) {
        $middleware->terminate(exemptionRequest($path), new Response('Not Found', 404));
    }

    expect(VisitorIgnore::where('type', 'ip')->where('value', '40.0.0.1')->exists())->toBeTrue();
});
