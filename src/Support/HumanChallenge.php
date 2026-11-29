<?php

namespace RPillz\LaravelVisitor\Support;

use GrantHolle\Altcha\Altcha;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Optional Altcha proof-of-work check that lets a real visitor lift an automatic block.
 *
 * A solved challenge earns a signed "pass" cookie bound to the visitor's IP and
 * User-Agent. The pass bypasses automatic blocks only — never manual ignore-list
 * blocks or bot rules — and it does not exempt the visitor from rate limiting, so a
 * scraper that solves one challenge still has to keep paying for more.
 *
 * @internal
 */
final class HumanChallenge
{
    public const COOKIE = 'visitor_pass';

    public function isAvailable(): bool
    {
        return (bool) config('visitor.challenge.enabled', true)
            && class_exists(Altcha::class)
            && app()->bound(Altcha::class)
            && filled(config('altcha.hmac_key'));
    }

    public function issuePass(Request $request): Cookie
    {
        $minutes = max(1, (int) config('visitor.challenge.pass_duration', 720));
        $expires = now()->addMinutes($minutes)->getTimestamp();

        return cookie(
            name: self::COOKIE,
            value: $expires.'.'.$this->sign($request, $expires),
            minutes: $minutes,
            secure: $request->isSecure(),
            httpOnly: true,
            sameSite: 'lax',
        );
    }

    public function hasValidPass(Request $request): bool
    {
        $value = $request->cookie(self::COOKIE);

        if (! is_string($value) || ! str_contains($value, '.') || ! $this->isAvailable()) {
            return false;
        }

        [$expires, $signature] = explode('.', $value, 2);

        if (! ctype_digit($expires) || (int) $expires < time()) {
            return false;
        }

        return hash_equals($this->sign($request, (int) $expires), $signature);
    }

    /**
     * Not bound to the header fingerprint: it hashes Accept and the full header list,
     * which differ between page loads, form posts, and XHR/Livewire requests.
     */
    private function sign(Request $request, int $expires): string
    {
        return hash_hmac('sha256', implode('|', [$expires, $request->ip(), $request->userAgent() ?? '']), 'visitor-pass|'.config('app.key'));
    }
}
