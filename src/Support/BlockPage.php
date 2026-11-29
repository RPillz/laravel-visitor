<?php

namespace RPillz\LaravelVisitor\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;

/**
 * Builds the response a blocked or rate-limited visitor sees: an explanatory HTML page
 * for browsers, JSON for API clients, and plain text for everything else.
 *
 * @internal
 */
final class BlockPage
{
    /** Reasons a solved challenge can lift. Manual and bot blocks are deliberate. */
    public const LIFTABLE = ['auto', 'rate_limit'];

    private const MESSAGES = [403 => 'Forbidden', 404 => 'Not Found', 429 => 'Too Many Requests'];

    public function __construct(private HumanChallenge $challenge) {}

    public function render(Request $request, int $status, string $reason, ?int $expiresAt = null, ?int $retryAfter = null): Response
    {
        $message = self::MESSAGES[$status] ?? '';
        $headers = $retryAfter !== null && $status === 429 ? ['Retry-After' => (string) max(1, $retryAfter)] : [];

        // Probe paths answer 404 to scanners — nothing to explain to a person.
        if ($status === 404 || ! config('visitor.block_page.enabled', true)) {
            return response($message, $status, $headers);
        }

        if ($request->expectsJson()) {
            return response()->json(array_filter([
                'message' => $message,
                'reason' => $reason,
                'retry_after' => $headers['Retry-After'] ?? null,
            ]), $status, $headers);
        }

        if (! $request->acceptsHtml()) {
            return response($message, $status, $headers);
        }

        $html = view(config('visitor.block_page.view', 'laravel-visitor::blocked'), [
            'status' => $status,
            'reason' => $reason,
            'expiresAt' => $expiresAt ? Carbon::createFromTimestamp($expiresAt) : null,
            'retryAfter' => $retryAfter,
            'ip' => $request->ip(),
            'reference' => now()->utc()->format('Y-m-d H:i').' UTC',
            'contact' => $this->contactUrl(),
            'challenge' => $this->challengeData($request, $reason),
        ])->render();

        return response($html, $status, $headers + [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'no-store',
            'X-Robots-Tag' => 'noindex',
        ]);
    }

    /**
     * @return array{challengeUrl: string, verifyUrl: string, scriptUrl: string, return: string, token: string, error: ?string}|null
     */
    private function challengeData(Request $request, string $reason): ?array
    {
        if (! in_array($reason, self::LIFTABLE, true)
            || ! $request->hasSession()
            || ! $this->challenge->isAvailable()
            || ! Route::has('visitor.challenge.verify')) {
            return null;
        }

        $session = $request->session();

        return [
            'challengeUrl' => route('visitor.challenge'),
            'verifyUrl' => route('visitor.challenge.verify'),
            'scriptUrl' => (string) config('visitor.challenge.script_url', 'https://cdn.jsdelivr.net/npm/altcha/dist/altcha.min.js'),
            // A blocked form post or XHR can't be replayed — send the visitor back to the page they were on.
            'return' => $request->isMethod('GET') ? $request->fullUrl() : ($request->headers->get('referer') ?: url('/')),
            'token' => $session->token(),
            'error' => $session->get('visitor_challenge_error'),
        ];
    }

    private function contactUrl(): ?string
    {
        $contact = config('visitor.block_page.contact');

        if (! is_string($contact) || $contact === '') {
            return null;
        }

        if (filter_var($contact, FILTER_VALIDATE_EMAIL)) {
            return 'mailto:'.$contact;
        }

        return str_starts_with($contact, 'mailto:') || str_starts_with($contact, 'http://') || str_starts_with($contact, 'https://')
            ? $contact
            : null;
    }
}
