<?php

namespace RPillz\LaravelVisitor\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use RPillz\LaravelVisitor\LaravelVisitor;

/**
 * Rate-limiter bucket keys for a single client, shared by the middleware (which counts)
 * and the challenge controller (which resets them once a visitor proves they are human).
 *
 * @internal
 */
final class ClientLimits
{
    public function __construct(
        private HeaderFingerprint $headerFingerprint,
        private HumanChallenge $humanChallenge,
    ) {}

    /**
     * Request-rate bucket. The header fingerprint alone is shared by every visitor on the
     * same browser + locale, so it is always paired with the IP — otherwise ordinary
     * combined traffic trips the limit and blocks everyone at once.
     *
     * A visitor holding a challenge pass gets a bucket of their own, keyed by the pass:
     * solving a challenge starts a fresh allowance (the form post that earns the pass has
     * different headers, so it can't reset the fingerprint bucket), while a scraper that
     * solves one still has to solve another every threshold requests.
     */
    public function rateKey(Request $request): string
    {
        $prefix = 'visitor_rl_'.LaravelVisitor::resolveConnection().'_';

        if ($this->humanChallenge->hasValidPass($request)) {
            return $prefix.'pass_'.hash('sha256', (string) $request->cookie(HumanChallenge::COOKIE));
        }

        return $prefix.hash('sha256', $request->ip().'|'.$this->headerFingerprint->compute($request));
    }

    public function notFoundKey(Request $request): string
    {
        return 'visitor_404_'.LaravelVisitor::resolveConnection().'_'.$request->ip();
    }

    /** Counts challenge pages served to a client that keeps not solving them. */
    public function challengeKey(Request $request): string
    {
        return 'visitor_challenge_'.LaravelVisitor::resolveConnection().'_'.$request->ip();
    }

    /** Rate buckets need no reset here: a new pass gets a fresh one (see rateKey()). */
    public function clear(Request $request): void
    {
        RateLimiter::clear($this->notFoundKey($request));
        RateLimiter::clear($this->challengeKey($request));
    }
}
