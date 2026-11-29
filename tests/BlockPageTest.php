<?php

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use RPillz\LaravelVisitor\LaravelVisitorServiceProvider;
use RPillz\LaravelVisitor\Models\VisitorIgnore;

beforeEach(function () {
    config([
        'visitor.block_verified_bots' => [],
        'visitor.block_unverified_bots' => false,
        'visitor.verified_crawlers.enabled' => false,
        'visitor.rate_limit.enabled' => true,
        'visitor.rate_limit.threshold' => 2,
        'visitor.rate_limit.auto_block' => false,
    ]);
    Cache::flush();
    Queue::fake();

    Route::middleware('web')->get('page', fn () => 'OK');
});

function blockIp(bool $automatic, ?DateTimeInterface $expiresAt = null, string $ip = '127.0.0.1'): void
{
    VisitorIgnore::create(['type' => 'ip', 'value' => $ip, 'is_blocked' => true, 'is_automatic' => $automatic, 'expires_at' => $expiresAt]);
    Cache::flush();
}

it('explains an automatic block in an HTML page', function () {
    blockIp(true, now()->addDays(3));

    $this->get('page')
        ->assertStatus(403)
        ->assertHeader('Content-Type', 'text/html; charset=UTF-8')
        ->assertSee('Access temporarily paused')
        ->assertSee('shared connection')
        ->assertSee('lifts automatically in 3 days')
        ->assertSee('127.0.0.1');
});

it('offers the human challenge for an automatic block', function () {
    blockIp(true);

    $this->get('page')
        ->assertStatus(403)
        ->assertSee('<altcha-widget', false)
        ->assertSee(route('visitor.challenge'), false)
        ->assertSee(route('visitor.challenge.verify'), false);
});

it('does not offer the challenge for a manual block', function () {
    blockIp(false);

    $this->get('page')
        ->assertStatus(403)
        ->assertSee('Access restricted')
        ->assertDontSee('<altcha-widget', false);
});

it('does not offer the challenge when altcha is not configured', function () {
    config(['altcha.hmac_key' => null]);
    blockIp(true);

    $this->get('page')
        ->assertStatus(403)
        ->assertSee('Access temporarily paused')
        ->assertDontSee('<altcha-widget', false);
});

it('shows the contact link when configured', function () {
    config(['visitor.block_page.contact' => 'help@example.com']);
    blockIp(false);

    $this->get('page')->assertSee('mailto:help@example.com', false);
});

it('answers JSON clients with JSON', function () {
    blockIp(true);

    $this->getJson('page')
        ->assertStatus(403)
        ->assertExactJson(['message' => 'Forbidden', 'reason' => 'auto']);
});

it('falls back to plain text when the block page is disabled', function () {
    config(['visitor.block_page.enabled' => false]);
    blockIp(true);

    $response = $this->get('page')->assertStatus(403);

    expect($response->getContent())->toBe('Forbidden');
});

it('explains a rate limit with a Retry-After header', function () {
    $this->get('page')->assertOk();
    $this->get('page')->assertOk();

    $this->get('page')
        ->assertStatus(429)
        ->assertHeader('Retry-After')
        ->assertSee('Slow down a moment')
        ->assertSee('<altcha-widget', false);
});

it('still answers probe paths with a plain 404', function () {
    Route::middleware('web')->get('wp-login.php', fn () => 'OK');

    $response = $this->get('wp-login.php')->assertStatus(404);

    expect($response->getContent())->toBe('Not Found');
});

it('publishes views to the path the laravel-visitor namespace overrides from', function () {
    $paths = ServiceProvider::pathsToPublish(LaravelVisitorServiceProvider::class, 'laravel-visitor-views');

    expect(array_values($paths))->toBe([resource_path('views/vendor/laravel-visitor')]);
    expect(app('view')->exists('laravel-visitor::blocked'))->toBeTrue();
});
