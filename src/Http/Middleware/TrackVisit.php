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
use RPillz\LaravelVisitor\Support\HeaderFingerprint;
use RPillz\LaravelVisitor\Support\VerifiedCrawlerResolver;
use Symfony\Component\HttpFoundation\Response;

class TrackVisit
{
    public function __construct(
        protected LaravelVisitor $visitor,
        protected AgentResolver $agentResolver,
        protected HeaderFingerprint $headerFingerprint,
        protected VerifiedCrawlerResolver $verifiedCrawlerResolver,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if ($this->isBlocked($request)) {
            return $this->blockResponse($request);
        }

        $isAllowedPath = $this->isAllowedPath($request);
        $isExempt = $isAllowedPath || $this->isExemptAuthenticated();

        if (! $isAllowedPath && config('visitor.block_probes', true)) {
            if ($this->isProbe($request) && ! $this->verifiedCrawlerResolver->isVerified($request)) {
                $this->autoBlock($request);

                return $this->blockResponse($request, 404);
            }

            if (! $isExempt && $this->hasExceeded404RateLimit($request)) {
                return $this->blockResponse($request, 429);
            }
        }

        if (! $isExempt && $this->hasExceededFingerprintRateLimit($request)) {
            return $this->blockResponse($request, 429);
        }

        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        $isVerified = $this->verifiedCrawlerResolver->isVerified($request);
        $skipAutoBlocking = $isVerified || $this->isAllowedPath($request) || $this->isExemptAuthenticated();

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

    protected function blockResponse(Request $request, int $status = 403): Response
    {
        if (config('visitor.log_blocks', false)) {
            $this->trackBlocked($request);
        }

        $messages = [403 => 'Forbidden', 404 => 'Not Found', 429 => 'Too Many Requests'];

        return response($messages[$status] ?? '', $status);
    }

    protected function hasExceeded404RateLimit(Request $request): bool
    {
        if (! $request->ip()) {
            return false;
        }

        $config = config('visitor.probe_404', []);
        $threshold = (int) ($config['threshold'] ?? 10);
        $key = 'visitor_404_'.LaravelVisitor::resolveConnection().'_'.$request->ip();

        return RateLimiter::tooManyAttempts($key, $threshold);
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

        if (config('visitor.rate_limit.auto_block', true) && RateLimiter::tooManyAttempts($key, $threshold)) {
            $this->autoBlock($request);
        }
    }

    /**
     * Rate-limit bucket for a single client. The header fingerprint alone is shared by
     * every visitor on the same browser + locale, so it is always paired with the IP —
     * otherwise ordinary combined traffic trips the limit and blocks everyone at once.
     */
    protected function rateLimitKey(Request $request): string
    {
        return 'visitor_rl_'.LaravelVisitor::resolveConnection().'_'.hash('sha256', $request->ip().'|'.$this->headerFingerprint->compute($request));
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
        $duration = config('visitor.probe_block_duration');
        $expiresAt = $duration ? now()->addMinutes((int) $duration) : null;

        // IP only: a header fingerprint is shared by many legitimate visitors, so blocking
        // one automatically would lock out everyone with the same browser and locale.
        // Fingerprints can still be blocked manually from the ignore list.
        if ($request->ip()) {
            VisitorIgnore::updateOrCreate(
                ['type' => 'ip', 'value' => $request->ip()],
                ['is_blocked' => true, 'is_automatic' => true, 'expires_at' => $expiresAt],
            );
        }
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

        $key = 'visitor_404_'.LaravelVisitor::resolveConnection().'_'.$request->ip();

        // Count distinct missing paths, not raw hits: a person refreshing one broken
        // page is not a scanner walking a list of paths.
        $seenKey = $key.'_'.hash('sha256', $request->path());

        if (! Cache::add($seenKey, true, $window * 60)) {
            return;
        }

        RateLimiter::hit($key, $window * 60);

        if (RateLimiter::tooManyAttempts($key, $threshold)) {
            $this->autoBlock($request);
        }
    }

    protected function isBlocked(Request $request): bool
    {
        $list = $this->getIgnoreList();

        if ($request->ip()) {
            foreach ($list['ip'] ?? [] as $entry) {
                if ($entry['is_blocked'] && $entry['value'] === $request->ip() && $this->isActive($entry)) {
                    return true;
                }
            }
        }

        if (auth()->check()) {
            foreach ($list['user_id'] ?? [] as $entry) {
                if ($entry['is_blocked'] && $entry['value'] === (string) auth()->id() && $this->isActive($entry)) {
                    return true;
                }
            }
        }

        if ($request->userAgent()) {
            foreach ($list['user_agent'] ?? [] as $entry) {
                if ($entry['is_blocked'] && Str::is($entry['value'], $request->userAgent()) && $this->isActive($entry)) {
                    return true;
                }
            }
        }

        $fingerprint = $this->headerFingerprint->compute($request);
        foreach ($list['header_fingerprint'] ?? [] as $entry) {
            if ($entry['is_blocked'] && $entry['value'] === $fingerprint && $this->isActive($entry)) {
                return true;
            }
        }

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
                    'expires_at' => $item->expires_at?->getTimestamp(),
                ])->values()->all())
                ->all();
        });
    }
}
