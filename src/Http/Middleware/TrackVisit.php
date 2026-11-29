<?php

namespace RPillz\LaravelVisitor\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use RPillz\LaravelVisitor\Jobs\TrackVisitJob;
use RPillz\LaravelVisitor\LaravelVisitor;
use RPillz\LaravelVisitor\Models\VisitorIgnore;
use RPillz\LaravelVisitor\Support\AgentResolver;
use RPillz\LaravelVisitor\Support\BlockPage;
use RPillz\LaravelVisitor\Support\ClientLimits;
use RPillz\LaravelVisitor\Support\HeaderFingerprint;
use RPillz\LaravelVisitor\Support\HumanChallenge;
use RPillz\LaravelVisitor\Support\VerifiedCrawlerResolver;
use Symfony\Component\HttpFoundation\Response;

class TrackVisit
{
    /** Request attribute holding the reason handle() blocked this request, read back in terminate(). */
    protected const BLOCKED_ATTRIBUTE = 'visitor.block_reason';

    /** Request attribute carrying the block details from block() through to blockResponse(). */
    protected const BLOCK_CONTEXT_ATTRIBUTE = 'visitor.block_context';

    /** Request attribute set when handle() answered with a challenge instead of a block. */
    protected const CHALLENGED_ATTRIBUTE = 'visitor.challenged';

    protected HumanChallenge $humanChallenge;

    protected BlockPage $blockPage;

    protected ClientLimits $clientLimits;

    public function __construct(
        protected LaravelVisitor $visitor,
        protected AgentResolver $agentResolver,
        protected HeaderFingerprint $headerFingerprint,
        protected VerifiedCrawlerResolver $verifiedCrawlerResolver,
        ?HumanChallenge $humanChallenge = null,
        ?BlockPage $blockPage = null,
        ?ClientLimits $clientLimits = null,
    ) {
        $this->humanChallenge = $humanChallenge ?? app(HumanChallenge::class);
        $this->blockPage = $blockPage ?? app(BlockPage::class);
        $this->clientLimits = $clientLimits ?? app(ClientLimits::class);
    }

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->isChallengeRoute($request)) {
            return $next($request);
        }

        $block = $this->findBlock($request);

        // A solved challenge lifts automatic blocks only; manual and bot blocks are deliberate.
        if ($block && ! ($block['reason'] === 'auto' && $this->humanChallenge->hasValidPass($request))) {
            return $this->block($request, 403, $block['reason'], $block['expires_at']);
        }

        $isAllowedPath = $this->isAllowedPath($request);
        $isExempt = $isAllowedPath || $this->isExemptAuthenticated();

        if (! $isAllowedPath && config('visitor.block_probes', true)) {
            if ($this->isProbe($request) && ! $this->verifiedCrawlerResolver->isVerified($request)) {
                $this->autoBlock($request);

                return $this->block($request, 404, 'probe');
            }

            if (! $isExempt && $this->hasExceeded404RateLimit($request)) {
                return $this->rateLimitResponse($request, $this->clientLimits->notFoundKey($request), $this->challengesInsteadOfBlocking('probe_404'));
            }
        }

        if (! $isExempt && $this->hasExceededFingerprintRateLimit($request)) {
            return $this->rateLimitResponse($request, $this->rateLimitKey($request), $this->challengesInsteadOfBlocking('rate_limit'));
        }

        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        if ($this->isChallengeRoute($request)) {
            return;
        }

        if ($request->attributes->get(self::CHALLENGED_ATTRIBUTE)) {
            $this->escalateUnsolvedChallenges($request);
        }

        $isVerified = $this->verifiedCrawlerResolver->isVerified($request);

        // Requests already turned away in handle() don't count again: a blocked client
        // retrying would otherwise keep re-triggering the limiters.
        $skipAutoBlocking = $isVerified
            || $request->attributes->has(self::BLOCKED_ATTRIBUTE)
            || $this->isAllowedPath($request)
            || $this->isExemptAuthenticated();

        if ($this->shouldTrack($request, $response)) {
            ($isVerified ? $this->visitor->verified() : $this->visitor)->track($request);
        }

        if (! $skipAutoBlocking) {
            $this->maybeBlockFor404s($request, $response);
            $this->trackFingerprintRate($request, $response);
        }
    }

    protected function shouldTrack(Request $request, Response $response): bool
    {
        if (! in_array(strtoupper($request->method()), config('visitor.track_methods', ['GET']))) {
            return false;
        }

        if (! $response->isSuccessful() && ! $response->isRedirection()) {
            return false;
        }

        if (in_array($request->ip(), config('visitor.exclude_ips', []))) {
            return false;
        }

        foreach (config('visitor.exclude_paths', []) as $pattern) {
            if (Str::is($pattern, $request->path())) {
                return false;
            }
        }

        if (! config('visitor.track_bots', true) && $request->userAgent()
            && $this->agentResolver->isBot($request->userAgent())) {
            return false;
        }

        if ($this->isIgnored($request)) {
            return false;
        }

        return true;
    }

    /**
     * Turns the request away. The details travel on the request so that blockResponse()
     * keeps its original signature for subclasses that override it.
     *
     * @param  string  $reason  'auto', 'manual', 'bot', 'rate_limit' or 'probe'
     */
    protected function block(Request $request, int $status, string $reason, ?int $expiresAt = null, ?int $retryAfter = null): Response
    {
        $request->attributes->set(self::BLOCKED_ATTRIBUTE, $reason);
        $request->attributes->set(self::BLOCK_CONTEXT_ATTRIBUTE, ['expires_at' => $expiresAt, 'retry_after' => $retryAfter]);

        return $this->blockResponse($request, $status);
    }

    protected function blockResponse(Request $request, int $status = 403): Response
    {
        if (config('visitor.log_blocks', false)) {
            $this->trackBlocked($request);
        }

        $reason = $request->attributes->get(self::BLOCKED_ATTRIBUTE) ?? ($status === 429 ? 'rate_limit' : 'manual');
        $context = $request->attributes->get(self::BLOCK_CONTEXT_ATTRIBUTE, []);

        return $this->blockPage->render($request, $status, $reason, $context['expires_at'] ?? null, $context['retry_after'] ?? null);
    }

    protected function rateLimitResponse(Request $request, string $key, bool $challenge): Response
    {
        if ($challenge) {
            $request->attributes->set(self::CHALLENGED_ATTRIBUTE, true);
        }

        return $this->block($request, 429, 'rate_limit', retryAfter: RateLimiter::availableIn($key));
    }

    /**
     * Whether crossing this limiter's threshold should show a challenge rather than write
     * an automatic IP block. Read with an in-code default: published configs predate the key.
     */
    protected function challengesInsteadOfBlocking(string $limiter): bool
    {
        $action = $limiter === 'probe_404'
            ? (config('visitor.probe_404', [])['action'] ?? 'block')
            : config('visitor.rate_limit.action', 'block');

        return $action === 'challenge' && $this->humanChallenge->isAvailable();
    }

    /**
     * In challenge mode a client that keeps being shown the challenge without solving it
     * is almost certainly automated — fall back to an automatic block.
     */
    protected function escalateUnsolvedChallenges(Request $request): void
    {
        if (! $request->ip()) {
            return;
        }

        $key = $this->clientLimits->challengeKey($request);

        RateLimiter::hit($key, max(1, (int) config('visitor.challenge.escalate_window', 10)) * 60);

        if (RateLimiter::attempts($key) >= max(1, (int) config('visitor.challenge.escalate_after', 20))) {
            $this->autoBlock($request);
        }
    }

    protected function isChallengeRoute(Request $request): bool
    {
        return $request->routeIs('visitor.challenge', 'visitor.challenge.verify');
    }

    protected function hasExceeded404RateLimit(Request $request): bool
    {
        if (! $request->ip()) {
            return false;
        }

        $config = config('visitor.probe_404', []);
        $threshold = (int) ($config['threshold'] ?? 10);

        return RateLimiter::tooManyAttempts($this->clientLimits->notFoundKey($request), $threshold);
    }

    protected function hasExceededFingerprintRateLimit(Request $request): bool
    {
        if (! config('visitor.rate_limit.enabled', false)) {
            return false;
        }

        $threshold = (int) config('visitor.rate_limit.threshold', 60);

        return RateLimiter::tooManyAttempts($this->rateLimitKey($request), $threshold);
    }

    protected function trackFingerprintRate(Request $request, Response $response): void
    {
        if (! config('visitor.rate_limit.enabled', false)) {
            return;
        }

        // Do not count responses that are themselves rate-limit rejections.
        if ($response->getStatusCode() === 429) {
            return;
        }

        $threshold = (int) config('visitor.rate_limit.threshold', 60);
        $window = (int) config('visitor.rate_limit.window', 1);
        $key = $this->rateLimitKey($request);

        RateLimiter::hit($key, $window * 60);

        if (config('visitor.rate_limit.auto_block', true)
            && RateLimiter::tooManyAttempts($key, $threshold)
            && ! $this->challengesInsteadOfBlocking('rate_limit')) {
            $this->autoBlock($request);
        }
    }

    /**
     * Rate-limit bucket for a single client (IP paired with header fingerprint).
     */
    protected function rateLimitKey(Request $request): string
    {
        return $this->clientLimits->rateKey($request);
    }

    /**
     * Logged-in users are never auto-blocked or rate-limited: scanners don't authenticate,
     * and a real user retrying a broken page shouldn't lock themselves (and their IP) out.
     */
    protected function isExemptAuthenticated(): bool
    {
        return config('visitor.exempt_authenticated', true) && auth()->check();
    }

    protected function trackBlocked(Request $request): void
    {
        $connection = LaravelVisitor::resolveConnection();
        $path = '/'.ltrim($request->path(), '/');
        $anonymous = config('visitor.anonymous', false);

        TrackVisitJob::dispatch(
            dbConnection: $connection,
            url: $request->fullUrl(),
            path: $path,
            query: $request->getQueryString(),
            referrer: $request->header('referer'),
            ipAddress: $request->ip(),
            userAgent: $request->userAgent(),
            sessionId: $request->hasSession() ? $request->session()->getId() : null,
            isUser: auth()->check(),
            userId: (! $anonymous && auth()->check()) ? auth()->id() : null,
            isBlocked: true,
            isVerified: $this->verifiedCrawlerResolver->isVerified($request),
            headerFingerprint: $this->headerFingerprint->compute($request),
            looksLikeBrowser: $this->headerFingerprint->looksLikeBrowser($request),
        )
            ->onConnection(config('visitor.queue.connection'))
            ->onQueue(config('visitor.queue.name', 'default'));
    }

    protected function isProbe(Request $request): bool
    {
        $paths = config('visitor.probe_paths', []);

        if (empty($paths)) {
            return false;
        }

        foreach ($paths as $pattern) {
            if (Str::is($pattern, $request->path())) {
                return true;
            }
        }

        return false;
    }

    protected function isAllowedPath(Request $request): bool
    {
        $paths = config('visitor.allow_paths', []);

        if (empty($paths)) {
            return false;
        }

        foreach ($paths as $pattern) {
            if (Str::is($pattern, $request->path())) {
                return true;
            }
        }

        return false;
    }

    protected function autoBlock(Request $request): void
    {
        // IP only: a header fingerprint is shared by many legitimate visitors, so blocking
        // one automatically would lock out everyone with the same browser and locale.
        // Fingerprints can still be blocked manually from the ignore list.
        if (! $request->ip()) {
            return;
        }

        $duration = config('visitor.probe_block_duration');
        $expiresAt = $duration ? now()->addMinutes((int) $duration) : null;

        $existing = VisitorIgnore::where('type', 'ip')->where('value', $request->ip())->first();

        // Never rewrite a live manual entry: a permanent admin block must not turn into an
        // expiring (and challenge-liftable) automatic one, and an ignore-only entry such as
        // the admin's own IP must not become a block.
        if ($existing && ! $existing->is_automatic && (! $existing->expires_at || $existing->expires_at->isFuture())) {
            return;
        }

        if ($existing) {
            $existing->update(['is_blocked' => true, 'is_automatic' => true, 'expires_at' => $expiresAt]);

            return;
        }

        VisitorIgnore::create([
            'type' => 'ip',
            'value' => $request->ip(),
            'is_blocked' => true,
            'is_automatic' => true,
            'expires_at' => $expiresAt,
        ]);
    }

    protected function maybeBlockFor404s(Request $request, Response $response): void
    {
        if ($response->getStatusCode() !== 404) {
            return;
        }

        if (! $request->ip()) {
            return;
        }

        if ($this->isIgnored($request)) {
            return;
        }

        $config = config('visitor.probe_404', []);

        if (! config('visitor.block_probes', true)) {
            return;
        }

        $threshold = (int) ($config['threshold'] ?? 10);
        $window = (int) ($config['window'] ?? 5);

        $key = $this->clientLimits->notFoundKey($request);

        // Count distinct missing paths, not raw hits: a person refreshing one broken
        // page is not a scanner walking a list of paths.
        $seenKey = $key.'_'.hash('sha256', $request->path());

        if (! Cache::add($seenKey, true, $window * 60)) {
            return;
        }

        RateLimiter::hit($key, $window * 60);

        if (RateLimiter::tooManyAttempts($key, $threshold) && ! $this->challengesInsteadOfBlocking('probe_404')) {
            $this->autoBlock($request);
        }
    }

    protected function isBlocked(Request $request): bool
    {
        return $this->findBlock($request) !== null;
    }

    /**
     * Why this request is blocked, if it is. Manual entries and bot rules take precedence
     * over automatic ones, since only automatic blocks can be lifted by a challenge.
     *
     * @return array{reason: 'auto'|'manual'|'bot', expires_at: ?int}|null
     */
    protected function findBlock(Request $request): ?array
    {
        $list = $this->getIgnoreList();
        $automatic = null;
        $fingerprint = $this->headerFingerprint->compute($request);

        $matchers = [
            'ip' => fn (string $value) => $request->ip() !== null && $value === $request->ip(),
            'user_id' => fn (string $value) => auth()->check() && $value === (string) auth()->id(),
            'user_agent' => fn (string $value) => $request->userAgent() !== null && Str::is($value, $request->userAgent()),
            'header_fingerprint' => fn (string $value) => $value === $fingerprint,
        ];

        foreach ($matchers as $type => $matches) {
            foreach ($list[$type] ?? [] as $entry) {
                if (! $entry['is_blocked'] || ! $this->isActive($entry) || ! $matches((string) $entry['value'])) {
                    continue;
                }

                // Entries cached before is_automatic was added count as manual: the safe side.
                if (! ($entry['is_automatic'] ?? false)) {
                    return ['reason' => 'manual', 'expires_at' => $entry['expires_at']];
                }

                $automatic ??= ['reason' => 'auto', 'expires_at' => $entry['expires_at']];
            }
        }

        if ($this->isBlockedBot($request)) {
            return ['reason' => 'bot', 'expires_at' => null];
        }

        return $automatic;
    }

    protected function isBlockedBot(Request $request): bool
    {
        // Bot name and unverified bot checks — only run when the relevant config is active.
        $blockNames = config('visitor.block_verified_bots', []);
        $blockUnverified = config('visitor.block_unverified_bots', false);

        if (($blockNames || $blockUnverified) && $request->userAgent()) {
            $allowAgents = array_map(fn ($p) => '*'.$p.'*', config('visitor.allow_agents', []));

            if (! $allowAgents || ! Str::is($allowAgents, $request->userAgent())) {
                $botName = $this->agentResolver->botName($request->userAgent());

                if ($botName && in_array($botName, $blockNames, true)) {
                    return true;
                }

                if ($botName && $blockUnverified && ! $this->verifiedCrawlerResolver->isVerified($request)) {
                    return true;
                }
            }
        }

        return false;
    }

    protected function isIgnored(Request $request): bool
    {
        $list = $this->getIgnoreList();

        if ($request->ip()) {
            $active = collect($list['ip'] ?? [])->filter(fn ($e) => $this->isActive($e));
            if ($active->pluck('value')->contains($request->ip())) {
                return true;
            }
        }

        if (auth()->check()) {
            $active = collect($list['user_id'] ?? [])->filter(fn ($e) => $this->isActive($e));
            if ($active->pluck('value')->contains((string) auth()->id())) {
                return true;
            }
        }

        if ($request->userAgent()) {
            foreach ($list['user_agent'] ?? [] as $entry) {
                if ($this->isActive($entry) && Str::is($entry['value'], $request->userAgent())) {
                    return true;
                }
            }
        }

        return false;
    }

    protected function isActive(array $entry): bool
    {
        return ! $entry['expires_at'] || $entry['expires_at'] > time();
    }

    protected function getIgnoreList(): array
    {
        return Cache::remember('visitor.ignore_list.'.LaravelVisitor::resolveConnection(), now()->addMinutes(5), function () {
            return VisitorIgnore::where(function ($q) {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', now());
            })->get()
                ->groupBy('type')
                ->map(fn ($items) => $items->map(fn ($item) => [
                    'value' => $item->value,
                    'is_blocked' => (bool) $item->is_blocked,
                    'is_automatic' => (bool) $item->is_automatic,
                    'expires_at' => $item->expires_at?->getTimestamp(),
                ])->values()->all())
                ->all();
        });
    }
}
