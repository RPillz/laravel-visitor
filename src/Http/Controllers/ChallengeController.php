<?php

namespace RPillz\LaravelVisitor\Http\Controllers;

use GrantHolle\Altcha\Altcha;
use GrantHolle\Altcha\Rules\ValidAltcha;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use RPillz\LaravelVisitor\Support\ClientLimits;
use RPillz\LaravelVisitor\Support\HumanChallenge;

/**
 * Serves and verifies the Altcha challenge shown on the block page.
 *
 * @internal
 */
final class ChallengeController
{
    public function challenge(HumanChallenge $challenge): JsonResponse
    {
        abort_unless($challenge->isAvailable(), 404);

        // Our own endpoint rather than altcha's, so the expiry is generous enough for
        // a person (the vendor default is 10s) and doesn't depend on altcha.route.
        $data = app(Altcha::class)->createChallenge((int) config('visitor.challenge.expires', 120));

        return response()->json($data, 200, ['Cache-Control' => 'no-store']);
    }

    public function verify(Request $request, HumanChallenge $challenge, ClientLimits $limits): RedirectResponse
    {
        abort_unless($challenge->isAvailable(), 404);

        $return = $this->safeReturnUrl($request);

        $validator = Validator::make($request->only('altcha'), [
            'altcha' => ['required', 'string', new ValidAltcha],
        ]);

        if ($validator->fails() || ! $this->spend((string) $request->input('altcha'))) {
            return redirect()->to($return)->with('visitor_challenge_error', __('Verification failed. Please try again.'));
        }

        $limits->clear($request);

        return redirect()->to($return)->withCookie($challenge->issuePass($request));
    }

    /**
     * Each solution earns one pass. Without this, a single solve could be replayed until
     * the challenge expires, minting a fresh pass (and rate-limit allowance) every time.
     * Enforced here rather than relying on the host's altcha.single_use setting.
     */
    private function spend(string $payload): bool
    {
        return Cache::add('visitor_challenge_spent_'.hash('sha256', $payload), true, (int) config('visitor.challenge.expires', 120) + 1);
    }

    /** Only redirect back to this site — the return URL comes from the form. */
    private function safeReturnUrl(Request $request): string
    {
        $return = $request->input('return');

        if (! is_string($return) || $return === '' || str_contains($return, '\\')) {
            return url('/');
        }

        $parts = parse_url($return);

        if ($parts === false) {
            return url('/');
        }

        if (isset($parts['host'])) {
            $sameHost = strcasecmp($parts['host'], $request->getHost()) === 0;
            $scheme = strtolower($parts['scheme'] ?? '');
            $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);

            return $sameHost && $scheme === $request->getScheme() && $port === (int) $request->getPort()
                ? $return
                : url('/');
        }

        return str_starts_with($return, '/') && ! str_starts_with($return, '//') ? $return : url('/');
    }
}
