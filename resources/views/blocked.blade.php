@php
    $appName = config('app.name');

    [$heading, $lead, $detail] = match ($reason) {
        'rate_limit' => [
            __('Slow down a moment'),
            __('We received a lot of requests from your connection in a short time, so access is paused briefly. This protects the site from automated traffic.'),
            __('This is usually caused by opening many pages at once, or by a browser extension or app making requests in the background.'),
        ],
        'auto' => [
            __('Access temporarily paused'),
            __('Our automated protection noticed activity from your network that looked like a bot, such as many requests in a short time or visits to addresses that attackers commonly probe.'),
            __('If you are on a shared connection such as an office, school, public Wi-Fi or VPN, someone else using it may have triggered this. You have not done anything wrong.'),
        ],
        default => [
            __('Access restricted'),
            __('Access to this site from your connection has been restricted.'),
            __('If you believe this is a mistake, please contact the site owner and include the reference below.'),
        ],
    };

    $wait = $retryAfter
        ? \Carbon\CarbonInterval::seconds(max(1, $retryAfter))->cascade()->forHumans(['parts' => 1])
        : null;
@endphp
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>{{ $heading }}{{ $appName ? ' · '.$appName : '' }}</title>
    <style>
        :root {
            color-scheme: light dark;
            --bg: #f6f7f9;
            --card: #ffffff;
            --text: #1f2933;
            --muted: #5f6b7a;
            --border: #e3e7ec;
            --accent: #2563eb;
            --accent-soft: #e8efff;
            --error: #b42318;
            --error-soft: #fef3f2;
        }

        @media (prefers-color-scheme: dark) {
            :root {
                --bg: #0f1418;
                --card: #182026;
                --text: #e6eaee;
                --muted: #9aa6b2;
                --border: #2a343d;
                --accent: #7aa2ff;
                --accent-soft: #1d2a45;
                --error: #ff8a80;
                --error-soft: #3a1d1b;
            }
        }

        * { box-sizing: border-box; }

        body {
            margin: 0;
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 24px;
            background: var(--bg);
            color: var(--text);
            font: 16px/1.6 system-ui, -apple-system, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
        }

        main {
            width: 100%;
            max-width: 520px;
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 14px;
            padding: 36px 32px 28px;
        }

        .icon {
            width: 44px;
            height: 44px;
            border-radius: 50%;
            display: flex;
            align-items: center;
            justify-content: center;
            background: var(--accent-soft);
            color: var(--accent);
            margin-bottom: 20px;
        }

        .status {
            margin: 0 0 4px;
            font-size: 13px;
            font-weight: 600;
            letter-spacing: .04em;
            text-transform: uppercase;
            color: var(--muted);
        }

        h1 {
            margin: 0 0 16px;
            font-size: 24px;
            line-height: 1.3;
        }

        p { margin: 0 0 14px; }

        .muted { color: var(--muted); }

        .notice {
            margin: 20px 0;
            padding: 14px 16px;
            border-radius: 10px;
            background: var(--accent-soft);
        }

        .verify {
            margin: 24px 0 8px;
            padding-top: 22px;
            border-top: 1px solid var(--border);
        }

        .verify h2 {
            margin: 0 0 6px;
            font-size: 17px;
        }

        .error {
            margin: 12px 0;
            padding: 10px 14px;
            border-radius: 8px;
            background: var(--error-soft);
            color: var(--error);
            font-size: 15px;
        }

        altcha-widget {
            display: block;
            margin-top: 14px;
            --altcha-max-width: 100%;
        }

        a { color: var(--accent); }

        footer {
            margin-top: 26px;
            padding-top: 16px;
            border-top: 1px solid var(--border);
            font-size: 13px;
            color: var(--muted);
        }

        footer code {
            font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
            font-size: 12px;
            word-break: break-all;
        }
    </style>
    @if ($challenge)
        <script async defer type="module" src="{{ $challenge['scriptUrl'] }}"></script>
    @endif
</head>
<body>
    <main>
        <div class="icon" aria-hidden="true">
            <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/>
            </svg>
        </div>

        <p class="status">{{ $status }} · {{ $status === 429 ? __('Too many requests') : __('Forbidden') }}</p>
        <h1>{{ $heading }}</h1>

        <p>{{ $lead }}</p>
        <p class="muted">{{ $detail }}</p>

        @if ($reason === 'rate_limit' || $expiresAt)
            <div class="notice">
                @if ($reason === 'rate_limit')
                    {{ $wait ? __('Wait about :time, then refresh the page.', ['time' => $wait]) : __('Wait a minute, then refresh the page.') }}
                @else
                    {{ __('This lifts automatically in :time.', ['time' => $expiresAt->diffForHumans(['syntax' => \Carbon\CarbonInterface::DIFF_ABSOLUTE, 'parts' => 1, 'options' => \Carbon\CarbonInterface::ROUND])]) }}
                @endif
            </div>
        @endif

        @if ($challenge)
            <section class="verify">
                <h2>{{ __('Are you a person?') }}</h2>
                <p class="muted">{{ __('Confirm below to continue right away. Your browser solves a small puzzle, with no images to pick.') }}</p>

                @if ($challenge['error'])
                    <div class="error" role="alert">{{ $challenge['error'] }}</div>
                @endif

                <form id="visitor-verify" method="POST" action="{{ $challenge['verifyUrl'] }}">
                    <input type="hidden" name="_token" value="{{ $challenge['token'] }}">
                    <input type="hidden" name="return" value="{{ $challenge['return'] }}">
                    <input type="hidden" name="altcha" value="">
                    <altcha-widget challengeurl="{{ $challenge['challengeUrl'] }}" name="altcha_widget"></altcha-widget>
                    <noscript><p class="muted">{{ __('Verification needs JavaScript. Enable it, or wait for the restriction to lift.') }}</p></noscript>
                </form>
                <script>
                    document.querySelector('#visitor-verify altcha-widget').addEventListener('statechange', function (event) {
                        if (event.detail && event.detail.state === 'verified' && event.detail.payload) {
                            var form = document.getElementById('visitor-verify');
                            form.querySelector('input[name="altcha"]').value = event.detail.payload;
                            form.submit();
                        }
                    });
                </script>
            </section>
        @endif

        <footer>
            @if ($contact)
                <p>{!! __('Blocked by mistake? :link and include this reference.', ['link' => '<a href="'.e($contact).'">'.e(__('Contact the site owner')).'</a>']) !!}</p>
            @endif
            <div>{{ __('Reference') }}: <code>{{ $status }} · {{ $ip ?? __('unknown') }} · {{ $reference }}</code></div>
            @if ($appName)
                <div>{{ $appName }}</div>
            @endif
        </footer>
    </main>
</body>
</html>
