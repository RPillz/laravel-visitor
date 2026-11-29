<?php

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use RPillz\LaravelVisitor\Models\VisitorIgnore;
use RPillz\LaravelVisitor\Support\HumanChallenge;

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

function challengeBlock(bool $automatic = true, string $ip = '127.0.0.1'): void
{
    VisitorIgnore::create(['type' => 'ip', 'value' => $ip, 'is_blocked' => true, 'is_automatic' => $automatic]);
    Cache::flush();
}

function solveChallenge($test, array $headers = []): string
{
    $response = $test->withHeaders($headers)
        ->post(route('visitor.challenge.verify'), ['altcha' => 'valid', 'return' => url('page')])
        ->assertRedirect(url('page'))
        ->assertCookie(HumanChallenge::COOKIE);

    return $response->getCookie(HumanChallenge::COOKIE)->getValue();
}

it('serves a challenge to a blocked visitor', function () {
    challengeBlock();

    $challenge = $this->getJson(route('visitor.challenge'))
        ->assertOk()
        ->assertJsonStructure(['algorithm', 'challenge', 'salt', 'signature'])
        ->json();

    // Long enough for a person to solve (altcha's own default is 10s).
    parse_str((string) parse_url($challenge['salt'], PHP_URL_QUERY), $params);
    expect((int) $params['expires'])->toBeGreaterThanOrEqual(time() + 115);
});

it('accepts a solution from a blocked visitor', function () {
    challengeBlock();

    solveChallenge($this);
});

it('refuses to serve a challenge when altcha is not configured', function () {
    config(['altcha.hmac_key' => null]);

    $this->getJson(route('visitor.challenge'))->assertNotFound();
});

it('lifts an automatic block once the challenge is solved', function () {
    challengeBlock();
    $this->get('page')->assertStatus(403);

    $pass = solveChallenge($this);

    $this->withCookie(HumanChallenge::COOKIE, $pass)->get('page')->assertOk();

    // The IP entry stays, so anyone else on the network is still blocked.
    expect(VisitorIgnore::where('value', '127.0.0.1')->where('is_blocked', true)->exists())->toBeTrue();
});

it('does not lift a manual block', function () {
    challengeBlock(automatic: false);

    $pass = solveChallenge($this);

    $this->withCookie(HumanChallenge::COOKIE, $pass)->get('page')->assertStatus(403);
});

it('does not lift a bot rule', function () {
    config(['visitor.block_verified_bots' => ['ClaudeBot']]);
    $headers = ['User-Agent' => 'Mozilla/5.0 (compatible; ClaudeBot/1.0; +claudebot@anthropic.com)'];

    $pass = solveChallenge($this, $headers);

    $this->withHeaders($headers)->withCookie(HumanChallenge::COOKIE, $pass)->get('page')->assertStatus(403);
});

it('rejects a pass presented from a different IP', function () {
    challengeBlock(ip: '10.9.8.7');

    $pass = solveChallenge($this);

    $this->withServerVariables(['REMOTE_ADDR' => '10.9.8.7'])
        ->withCookie(HumanChallenge::COOKIE, $pass)
        ->get('page')
        ->assertStatus(403);
});

it('rejects a forged pass', function () {
    challengeBlock();

    $this->withCookie(HumanChallenge::COOKIE, (time() + 3600).'.forged')->get('page')->assertStatus(403);
});

it('clears the rate limit once the challenge is solved', function () {
    $this->get('page')->assertOk();
    $this->get('page')->assertOk();
    $this->get('page')->assertStatus(429);

    $pass = solveChallenge($this);

    $this->withCookie(HumanChallenge::COOKIE, $pass)->get('page')->assertOk();
});

it('issues only one pass per solution', function () {
    solveChallenge($this);

    $this->post(route('visitor.challenge.verify'), ['altcha' => 'valid', 'return' => url('page')])
        ->assertRedirect(url('page'))
        ->assertCookieMissing(HumanChallenge::COOKIE);
});

it('does not issue a pass for an invalid solution', function () {
    challengeBlock();

    $this->post(route('visitor.challenge.verify'), ['altcha' => 'wrong', 'return' => url('page')])
        ->assertRedirect(url('page'))
        ->assertCookieMissing(HumanChallenge::COOKIE)
        ->assertSessionHas('visitor_challenge_error');

    $this->get('page')->assertStatus(403)->assertSee('Verification failed');
});

it('only redirects back to this site', function (string $return) {
    $this->post(route('visitor.challenge.verify'), ['altcha' => 'valid', 'return' => $return])
        ->assertRedirect(url('/'));
})->with([
    'other host' => 'https://evil.example/page',
    'other port' => 'http://localhost:8080/page',
    'other scheme' => 'https://localhost:80/page',
    'scheme-relative' => '//evil.example/page',
    'backslash' => '/\\evil.example',
    'javascript' => 'javascript:alert(1)',
]);
