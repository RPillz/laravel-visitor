# Laravel Visitor

[![Latest Version on Packagist](https://img.shields.io/packagist/v/rpillz/laravel-visitor.svg?style=flat-square)](https://packagist.org/packages/rpillz/laravel-visitor)
[![GitHub Tests Action Status](https://github.com/rpillz/laravel-visitor/actions/workflows/run-tests.yml/badge.svg)](https://github.com/rpillz/laravel-visitor/actions?query=workflow%3Arun-tests+branch%3Amain)
[![Total Downloads](https://img.shields.io/packagist/dt/rpillz/laravel-visitor.svg?style=flat-square)](https://packagist.org/packages/rpillz/laravel-visitor)

Minimalist page-visit analytics for Laravel. Records visits to an isolated SQLite database, resolves country and device info in the background, and surfaces reports through a Filament admin panel plugin — with zero impact on page load times.

Fun fact; this started as a quick way to count visitors. I was blown away to discover tens-of-thousands of bots and crawlers visiting my site *every day*! This quickly package evolved to be more about blocking unwanted bots... while still keeping tabs on the real(?) visitors.
## Features

- All tracking runs on a **queued job** — never blocks a request
- **Separate database connection** (SQLite by default) keeps analytics data out of your main DB
- Resolves **country & city** from a local MaxMind GeoLite2 database (no external API calls)
- Detects **device type, browser, and OS** from the User-Agent string
- **Anonymous by default** — no user IDs or IPs stored without opt-in
- User ID tracking opt-in, overridable per-call via `Visitor::anonymous()`
- **Bot tracking** — records bots with their name and header fingerprint; unidentified non-browser requests labelled automatically
- **Probe path blocking** — auto-blocks scanners hitting known attack paths (wp-admin, .env, etc.)
- **404 rate-limit blocking** — auto-blocks IPs that rack up too many 404s in a short window
- **Request rate limiting** — auto-blocks fingerprints that exceed a per-minute request threshold
- **Header fingerprinting** — tracks and blocks bots that rotate IPs
- **Verified crawler passthrough** — search engines (Google, Bing, etc.) verified via rDNS or published IP lists bypass auto-blocking
- **Bot name blocking** — blocks known scrapers and AI crawlers by name, even when IP-verified
- **Unverified bot blocking** — blocks any crawler that cannot prove its identity
- **Agent allow-list** — exempt specific User-Agent substrings (uptime monitors, internal crawlers) from bot-name blocking
- **Managed robots.txt** — optionally serve `/robots.txt` with `Disallow` rules via config
- **Database-driven ignore/block list** — block by IP, user ID, user agent wildcard, or header fingerprint via Filament UI; soft-ignore or hard-block (403 returned); temporary or permanent
- **Block logging** — records blocked requests for auditing
- **Friendly block page** — blocked and rate-limited visitors see a page explaining what happened and how to get back in (JSON for API clients)
- **Human verification (optional)** — real visitors can lift an automatic block or rate limit by solving a self-hosted [Altcha](https://altcha.org) proof-of-work challenge
- **Filament v5 plugin** with an analytics dashboard and bot management: stats overview, visits chart, top pages, referrers, device breakdown, bot stats, bot list, and ignore/block list management

## Requirements

- PHP 8.4+
- Laravel 11+
- Filament 5+ (only required for the admin panel plugin)

## Installation

```bash
composer require rpillz/laravel-visitor
```

Run the install command:

```bash
php artisan visitor:install
```

This publishes the config file, publishes the migration, creates the SQLite database file if needed, and runs the migration. You can also do these steps manually:

```bash
php artisan vendor:publish --tag="visitor-config"
php artisan vendor:publish --tag="visitor-migrations"
php artisan migrate
```

### Database connection

By default the package registers a `visitor` SQLite connection automatically, writing to `storage/app/visitor.sqlite`. No changes to your `database.php` are needed unless you want to point it at a different database:

```php
// config/database.php
'visitor' => [
    'driver' => 'sqlite',
    'database' => storage_path('app/analytics.sqlite'),
],
```

Or set the `VISITOR_DB_CONNECTION` environment variable to use an existing named connection from your app.

### Remote database (libSQL / Turso)

To store visit data in a remote [Turso](https://turso.tech) database or any libSQL-compatible endpoint, install the Turso driver:

```bash
composer require tursodatabase/turso-driver-laravel
```

Then configure your `.env`:

```env
# Remote-only (Turso cloud — no local file)
VISITOR_DB_DRIVER=libsql
VISITOR_DB_URL=libsql+wss://your-database.turso.io
VISITOR_DB_AUTH_TOKEN=your-auth-token

# Embedded replica (local SQLite file kept in sync with the remote)
VISITOR_DB_DRIVER=libsql
VISITOR_DB_URL=libsql+wss://your-database.turso.io
VISITOR_DB_AUTH_TOKEN=your-auth-token
VISITOR_DB_DATABASE=/absolute/path/to/local/replica.sqlite
```

The package auto-registers the connection — no changes to `config/database.php` are needed unless you have a naming conflict (see below).

> **Note:** The Turso driver requires the `libsql` PHP extension. See the [turso-driver-laravel documentation](https://github.com/tursodatabase/turso-driver-laravel) for installation instructions.

#### Naming conflicts

The Turso driver resolves connection config from `database.connections.libsql`. If your app already uses that key for another database, set `VISITOR_DB_CONNECTION` to a unique name and define the connection manually in your `config/database.php`:

```php
// config/database.php
'visitor_remote' => [
    'driver'    => 'libsql',
    'url'       => env('VISITOR_DB_URL'),
    'authToken' => env('VISITOR_DB_AUTH_TOKEN'),
    'prefix'    => '',
],
```

```env
VISITOR_DB_CONNECTION=visitor_remote
```

### GeoIP setup

Country and city resolution uses a local MaxMind GeoLite2 database. Download the free `GeoLite2-City.mmdb` file from [MaxMind](https://dev.maxmind.com/geoip/geolite2-free-geolocation-data) (free account required) and place it at:

```
storage/app/geoip/GeoLite2-City.mmdb
```

Override the path via `VISITOR_GEOIP_DATABASE` or in the config. Geo resolution is disabled by default — enable it with `VISITOR_GEOIP_ENABLED=true`. It is silently skipped if the database file is absent.

## Usage

### Automatic tracking via middleware

By default the package appends `visitor.track` to Laravel's `web` middleware group automatically, so all web routes are tracked with no extra configuration.

To disable auto-tracking and apply the middleware selectively, set `auto_track` to `false` in `config/visitor.php` (or `VISITOR_AUTO_TRACK=false` in your `.env`):

```php
// config/visitor.php
'auto_track' => false,
```

Then apply the alias to specific route groups:

```php
// routes/web.php
Route::middleware('visitor.track')->group(function () {
    Route::get('/', HomeController::class);
    // ...
});
```

Tracking fires in the middleware's `terminate()` method — after the response is sent to the browser.

### Manual tracking

Use the `Visitor` facade anywhere in your code:

```php
use RPillz\LaravelVisitor\Facades\Visitor;

Visitor::track($request);
```

### Anonymous tracking

By default (`anonymous = true`), no user IDs are ever stored. If you've enabled user ID storage globally (`anonymous = false`), you can force a specific call to skip it:

```php
Visitor::anonymous()->track($request);
```

To enable user ID storage globally, set this in `config/visitor.php`:

```php
'anonymous' => false,
```

### Multi-tenant support

If your app serves multiple tenants, you can route each tenant's visit data and ignore list to a separate database connection. Register a resolver once at boot and the package calls it lazily on every request — no per-request wiring needed:

```php
// AppServiceProvider::boot()
use RPillz\LaravelVisitor\LaravelVisitor;

LaravelVisitor::resolveConnectionUsing(function () {
    return tenant() ? 'tenant_' . tenant()->id : config('visitor.connection', 'visitor');
});
```

Both the `visits` table and the `visitor_ignores` table (including the Filament ignore list UI) will use whichever connection the resolver returns for the current request.

If no resolver is registered the package behaves exactly as normal, falling back to `config('visitor.connection', 'visitor')`.

#### Per-tenant database setup

You are responsible for registering each tenant's connection in `config/database.php` (or dynamically via `config([...])`) and running the package migrations against it before tracking begins. The package ships two migration stubs — `create_visits_table` and `create_visitor_ignores_table` — that you can run against each tenant connection as part of your tenant-provisioning flow.

#### Per-call connection override

To route a single tracking call to a specific connection without a global resolver:

```php
Visitor::setConnection('tenant_42')->track($request);
```

This takes priority over any registered resolver for that call only.

### Pruning old records

Schedule the prune command to keep your database tidy:

```php
// routes/console.php
Schedule::command('visitor:prune')->daily();
```

The default retention period is 90 days. Override per-run:

```bash
php artisan visitor:prune --days=90
```

## Blocking & Bot Protection

The middleware runs active blocking logic **before** the request reaches your application, so malicious scanners and repeat offenders are rejected at the edge with no application overhead.

### Probe path blocking

Requests hitting known scanner paths (wp-admin, .env, phpinfo, etc.) are automatically blocked and the requesting IP is added to the block list. Blocked requests receive a 404 response so scanners get no information about your stack.

Configure the paths and block duration in `config/visitor.php`:

```php
'block_probes' => true, // set false to disable entirely

'probe_paths' => [
    'wp-admin*',
    'wp-login*',
    '.env*',
    'phpinfo*',
    'xmlrpc.php',
    // add your own patterns — supports * and ? wildcards
],

'probe_block_duration' => env('VISITOR_PROBE_BLOCK_DURATION', 60*24*3), // minutes, null = permanent
```

The default block duration is 3 days (4320 minutes). Set to `null` for a permanent block, or use `VISITOR_PROBE_BLOCK_DURATION` to override. Set `VISITOR_BLOCK_PROBES=false` to disable probe blocking without touching the config file.

### 404 rate-limit blocking

IPs that generate too many 404 responses in a short window are automatically blocked. This catches scanners that don't match any specific probe path but are obviously enumerating your routes.

```php
'probe_404' => [
    'threshold' => env('VISITOR_PROBE_404_THRESHOLD', 5), // 404s before blocking
    'window'    => env('VISITOR_PROBE_404_WINDOW', 3),    // rolling window in minutes
],
```

Once the threshold is exceeded, further requests from that IP return 429 until the block expires.

### Header fingerprinting

The middleware computes a lightweight fingerprint from the request's HTTP headers. This fingerprint is stored alongside each visit and is used when auto-blocking — so a scanner that rotates IPs is still caught and blocked by its fingerprint.

Manual blocks via the Filament **Bot List** resource also prefer fingerprint-based blocks over user-agent wildcards when a fingerprint is available.

### Verified crawlers

When `verified_crawlers` is enabled, the middleware attempts to verify a crawler using two methods:

- **rDNS** — the bot's IP reverse-resolves to a hostname that forward-resolves back to the same IP, with a suffix matching a known search engine domain (Googlebot, Bingbot, DuckDuckBot, Yandex, Baidu, Applebot, Qwant, PetalSearch). These domains are hardcoded and do not need configuration.
- **IP lists** — the bot's IP is checked against CIDR prefix lists published by crawler operators. The default list covers ClaudeBot, BingBot, Meta crawlers, GPTBot, Perplexity, and others.

Verified bots bypass probe-path and 404-rate blocking and fingerprint rate limiting. Their visits are stored with `is_verified = true`.

```php
'verified_crawlers' => [
    'enabled'   => env('VISITOR_VERIFIED_CRAWLERS', true),
    'cache_ttl' => env('VISITOR_CRAWLER_CACHE_TTL', 1440), // minutes per IP
    'ip_lists'  => [
        'https://raw.githubusercontent.com/hexydec/ip-ranges/main/output/crawlers.json',
    ],
],
```

Verification results are cached per IP for `cache_ttl` minutes. IP list responses are cached for 24 hours.

### Allowing specific paths

Some public resources — an RSS/podcast feed, a webhook endpoint — get hit by bots often enough, and predictably enough, to look like probing or high-volume scraping. Add a pattern to `allow_paths` to exempt a path from that automatic layer:

```php
'allow_paths' => [
    'feed.xml', // podcast feed — polled constantly by directories and apps
],
```

Patterns support `*`/`?` wildcards and, like `probe_paths` and `exclude_paths`, are matched without a leading slash. An allowed path bypasses probe-path detection, the 404 rate limiter, and the fingerprint rate limiter — the same three mechanisms verified crawlers bypass. It does **not** bypass persistent manual blocks: a visitor already blocked by IP, fingerprint, user agent, or bot name in the ignore list is still blocked, even on an allowed path.

### Bot name blocking

Even verified crawlers can be blocked by name. `block_verified_bots` lists bot names (resolved from the User-Agent) that are rejected regardless of verification status. `block_unverified_bots` rejects any crawler that identifies itself by name but cannot be verified:

```php
// Blocked by name, even if IP-verified
'block_verified_bots' => [
    'ClaudeBot', 'GPTBot', 'PerplexityBot', 'Amazonbot', 'CCBot', 'Bytespider',
    'Meta-WebIndexer', 'Meta-ExternalAds', 'Meta-ExternalAgent',
    'Semrush', 'Ahrefs', 'DotBot', 'MJ12bot', 'Diffbot', 'PetalBot', 'Scrapy',
],

// Block any crawler that cannot prove its identity (default: true)
'block_unverified_bots' => env('VISITOR_BLOCK_UNVERIFIED_BOTS', true),
```

Search engines (Googlebot, Bingbot, etc.) are not in the `block_verified_bots` list by default — leave them unblocked so they continue to index your site.

### Allowing specific agents

Uptime monitors, internal crawlers, and other trusted services may be detected as bots but publish no IP list and have no rDNS to verify against. Add a substring of their User-Agent to `allow_agents` to let them through regardless of verification status:

```php
'allow_agents' => [
    'Phare',           // Phare uptime monitor
    'UptimeRobot',     // UptimeRobot
],
```

Each value is matched as a case-sensitive substring of the User-Agent string. An agent in this list bypasses both `block_verified_bots` and `block_unverified_bots` — it is never blocked by bot-name checks, though explicit IP/fingerprint/user-agent blocks in the ignore list still apply.

### Request rate limiting

The fingerprint rate limiter counts every request from a given header fingerprint within a rolling window, catching high-volume scrapers that only hit valid pages (and would never trigger the 404 limiter):

```php
'rate_limit' => [
    'enabled'    => env('VISITOR_RATE_LIMIT', true),
    'threshold'  => env('VISITOR_RATE_LIMIT_THRESHOLD', 60), // requests per window
    'window'     => env('VISITOR_RATE_LIMIT_WINDOW', 1),     // minutes
    'auto_block' => env('VISITOR_RATE_LIMIT_AUTO_BLOCK', true),
],
```

When `auto_block` is true, a fingerprint that exceeds the threshold is written to the block list so subsequent requests are caught by `isBlocked()` immediately — no further rate-limiter checks needed.

### robots.txt

The package can serve `GET /robots.txt` with `Disallow: /` entries for each listed User-agent. Useful for discouraging commercial SEO crawlers and AI scrapers that do respect `robots.txt`:

```php
'robots_txt' => [
    'enabled' => env('VISITOR_ROBOTS_TXT', false),
    'disallow' => [
        'ClaudeBot', 'Amazonbot', 'meta-externalagent',
        'meta-webindexer', 'meta-externalads',
        'GPTBot', 'Google-Extended', 'PerplexityBot', 'CCBot',
    ],
],
```

Leave `enabled` as `false` (the default) if your application already manages its own `robots.txt`. If you enable this, add `robots.txt` to `exclude_paths` so those hits are not recorded in your visit analytics.

Bots that ignore `robots.txt` are exactly the kind of traffic the probe-path, 404-rate, and fingerprint-rate blocking are designed to catch.

### Block page

Blocked (403) and rate-limited (429) browsers get an HTML page instead of a bare status line. It explains the reason in plain language, mentions shared networks and VPNs for automatic blocks, shows when an automatic block expires, and gives a reference (status, IP, time) the visitor can quote to you. JSON clients get `{"message": ..., "reason": ...}`, and other clients get plain text. Probe paths always answer a plain `404`.

```php
'block_page' => [
    'enabled' => env('VISITOR_BLOCK_PAGE', true),
    'view'    => 'laravel-visitor::blocked',
    'contact' => env('VISITOR_BLOCK_CONTACT'), // email address or URL shown to visitors
],
```

To restyle it, point `view` at your own Blade view or override it at `resources/views/vendor/laravel-visitor/blocked.blade.php`. The view receives `$status`, `$reason` (`auto`, `manual`, `bot` or `rate_limit`), `$expiresAt`, `$retryAfter`, `$ip`, `$reference`, `$contact` and `$challenge` (null when no challenge is offered).

### Human verification (Altcha)

Automatic blocks catch real people too: someone on the same office network, school Wi-Fi or VPN as a scanner, or someone who opens many tabs at once. With [grantholle/laravel-altcha](https://github.com/grantholle/laravel-altcha) installed, the block page offers a self-hosted proof-of-work challenge. No third-party account is needed, and there are no images to pick.

```bash
composer require grantholle/laravel-altcha
```

Add an HMAC key to `.env` (any long random string):

```env
ALTCHA_HMAC_KEY=<output of: php -r "echo bin2hex(random_bytes(32));">
```

```php
'challenge' => [
    'enabled'        => env('VISITOR_CHALLENGE', true),
    'path'           => 'visitor-verify',
    'expires'        => env('VISITOR_CHALLENGE_EXPIRES', 120), // seconds to solve a challenge
    'pass_duration'  => env('VISITOR_CHALLENGE_PASS', 720),    // minutes a solved challenge lasts
    'escalate_after' => 20,
    'escalate_window' => 10, // minutes
    'script_url'     => 'https://cdn.jsdelivr.net/npm/altcha/dist/altcha.min.js',
],
```

Solving the challenge sets a signed `visitor_pass` cookie bound to the visitor's IP and User-Agent:

- It lifts **automatic** blocks (probe paths, 404 rate, request rate). Manual ignore-list blocks and bot-name rules are never lifted.
- The IP's block entry stays, so anyone else on that network is still blocked.
- It does not exempt the visitor from rate limiting. A pass holder gets a fresh request allowance and has to solve again if they exceed it, so a scraper can't solve once and then crawl freely.

If your app sets a Content-Security-Policy, allow the widget script (`script_url`) and the inline script on the block page.

#### Challenge instead of block

By default, crossing the request-rate or 404-rate threshold writes an automatic IP block. That block affects everyone on the IP for `probe_block_duration` minutes. To show the challenge instead, set:

```php
'rate_limit' => [/* ... */ 'action' => 'challenge'],
'probe_404'  => [/* ... */ 'action' => 'challenge'],
```

The client gets a `429` page with the challenge, and nothing is written to the block list. A client shown `escalate_after` challenges within `escalate_window` minutes without solving one is then blocked automatically. If Altcha isn't installed or configured, `challenge` behaves like `block`.

### Block logging

Blocked requests are recorded by default for auditing. Disable if you do not need the log:

```php
'log_blocks' => env('VISITOR_LOG_BLOCKS', true),
```

When enabled, blocked requests are dispatched to the queue and stored as visit records with `is_blocked = true`. The `Visit` model's default global scope excludes these from all normal queries, so they never appear in analytics — only in the raw table.

## Ignore List & Block List

The ignore/block list controls what happens to a visitor:

- **Ignore** (tracking skipped) — the visit is silently not recorded; the request proceeds normally
- **Block** (`is_blocked = true`) — the request is rejected with a 403 before reaching your application

Entries can target:

| Type | Matches |
|---|---|
| `ip` | Exact IP address |
| `user_id` | Authenticated user ID |
| `user_agent` | User-Agent string (supports `*` and `?` wildcards) |
| `header_fingerprint` | Computed header fingerprint hash |

Entries can be **permanent** or **temporary** (`expires_at`). Automatic blocks (from probe detection and 404 rate limiting) are flagged `is_automatic = true` and are distinct from manually added entries.

### Managing the list

When the Filament plugin is registered, an **Ignore List** resource appears in the Analytics navigation group. From there you can add, edit, or remove entries.

**When an ignore entry is added**, all existing visit records matching that value are deleted immediately. Future visits are silently skipped.

**When a block entry is added**, the IP, user agent, or fingerprint is rejected at the middleware with a 403 — no application code runs at all.

The list is loaded from the database and cached for 5 minutes (`visitor.ignore_list.<connection>`). The cache is flushed automatically whenever an entry is added or removed.

## Filament Plugin

Register the plugin in your Filament panel provider:

```php
use RPillz\LaravelVisitor\Filament\VisitorPlugin;

public function panel(Panel $panel): Panel
{
    return $panel
        // ...
        ->plugins([
            VisitorPlugin::make(),
        ]);
}
```

This adds an **Analytics** page to your panel at `/your-panel/analytics` with the following widgets and resources:

### Analytics dashboard widgets

| Widget | Description |
|---|---|
| Overview Stats | Total visits, unique visitors (by session), today's count |
| Visits Chart | Line chart of visits over time — filter by 7, 30, or 90 days |
| Top Pages | Most-visited paths ranked by visit count |
| Top Referrers | Referring domains ranked by visit count |
| Devices & Browsers | Breakdown of device type, browser, and OS |
| Bot Stats | Total bot visits, today's count, and verified crawler count (hidden when `track_bots = false`) |
| Top Bots | Table of bots ranked by visit count with verified status (hidden when `track_bots = false`) |

### Resources

| Resource | Description |
|---|---|
| Bot List | All tracked bots grouped by name and fingerprint; one-click block action per entry |
| Ignore List | Full ignore/block list management — add entries by IP, user ID, user agent, or fingerprint |

The **Bot List** block action uses the header fingerprint when one is recorded, falling back to a wildcard user-agent rule (`*BotName*`) when not.

## Configuration

> **Horizon users:** `TrackVisitJob` is a high-frequency, low-importance job that will flood your Horizon dashboard. Add it to the `silenced` array in `config/horizon.php`:
>
> ```php
> 'silenced' => [
>     \RPillz\LaravelVisitor\Jobs\TrackVisitJob::class,
> ],
> ```

```php
// config/visitor.php

return [
    // Database connection for visit records
    'connection' => env('VISITOR_DB_CONNECTION', 'visitor'),

    // Queue connection and name for the tracking job
    'queue' => [
        'connection' => env('VISITOR_QUEUE_CONNECTION', null),
        'name'       => env('VISITOR_QUEUE_NAME', 'default'),
    ],

    // Automatically append visitor.track to the web middleware group
    'auto_track' => env('VISITOR_AUTO_TRACK', true),

    // Paths to exclude from tracking (supports * and ? wildcards)
    'exclude_paths' => [
        'admin*', '_debugbar*', 'horizon*', 'telescope*', 'livewire*', '_ignition*',
    ],

    // Track bot/crawler visits (stores bot_name, fingerprint, is_verified)
    'track_bots' => env('VISITOR_TRACK_BOTS', true),

    // Skip requests from these IPs
    'exclude_ips' => [],

    // Only track these HTTP methods
    'track_methods' => ['GET'],

    // Never store the authenticated user ID
    'anonymous' => true,

    // Never store IP addresses (also skips country/city resolution)
    'store_ip' => env('VISITOR_STORE_IP', false),

    // Prevent duplicate records for the same session+path within a rolling window
    'deduplication' => [
        'enabled' => env('VISITOR_DEDUP_ENABLED', true),
        'window'  => env('VISITOR_DEDUP_WINDOW', 30), // minutes
    ],

    // Local MaxMind GeoLite2 database for country/city resolution (disabled by default)
    'geoip' => [
        'enabled'  => env('VISITOR_GEOIP_ENABLED', false),
        'database' => env('VISITOR_GEOIP_DATABASE', storage_path('app/geoip/GeoLite2-City.mmdb')),
    ],

    // Bot names (resolved from User-Agent) to block even when IP-verified
    'block_verified_bots' => [
        'ClaudeBot', 'GPTBot', 'PerplexityBot', 'Amazonbot', 'CCBot', 'Bytespider',
        'Meta-WebIndexer', 'Meta-ExternalAds', 'Meta-ExternalAgent',
        'Semrush', 'Ahrefs', 'DotBot', 'MJ12bot', 'Diffbot', 'PetalBot', 'Scrapy',
    ],

    // Block any crawler that cannot be verified via rDNS or a published IP list
    'block_unverified_bots' => env('VISITOR_BLOCK_UNVERIFIED_BOTS', true),

    // User-Agent substrings that bypass block_verified_bots and block_unverified_bots
    'allow_agents' => [
        // 'Phare',
    ],

    // Fingerprint-based rate limiter — catches high-volume scrapers that hit only valid pages
    'rate_limit' => [
        'enabled'    => env('VISITOR_RATE_LIMIT', true),
        'threshold'  => env('VISITOR_RATE_LIMIT_THRESHOLD', 60), // requests per window
        'window'     => env('VISITOR_RATE_LIMIT_WINDOW', 1),     // minutes
        'auto_block' => env('VISITOR_RATE_LIMIT_AUTO_BLOCK', true),
        'action'     => env('VISITOR_RATE_LIMIT_ACTION', 'block'),   // or 'challenge'
    ],

    // Serve GET /robots.txt with Disallow entries for each listed User-agent
    'robots_txt' => [
        'enabled' => env('VISITOR_ROBOTS_TXT', false),
        'disallow' => [
            'ClaudeBot', 'Amazonbot', 'meta-externalagent',
            'meta-webindexer', 'meta-externalads',
            'GPTBot', 'Google-Extended', 'PerplexityBot', 'CCBot',
        ],
    ],

    // Auto-block IPs and fingerprints that hit probe paths; return 404
    'block_probes' => env('VISITOR_BLOCK_PROBES', true),

    // Record blocked requests as visits with is_blocked=true (excluded from analytics)
    'log_blocks' => env('VISITOR_LOG_BLOCKS', true),

    // Paths treated as probe/scanner activity (supports wildcards)
    'probe_paths' => [
        'wp-admin*', 'wp-login*', '.env*', 'phpinfo*', 'xmlrpc.php',
    ],

    // How long auto-blocks last (minutes); null = permanent
    'probe_block_duration' => env('VISITOR_PROBE_BLOCK_DURATION', 60 * 24 * 3), // 3 days

    // Auto-block IPs that hit this many 404s within the window
    'probe_404' => [
        'threshold' => env('VISITOR_PROBE_404_THRESHOLD', 5),
        'window'    => env('VISITOR_PROBE_404_WINDOW', 3), // minutes
        'action'    => env('VISITOR_PROBE_404_ACTION', 'block'), // or 'challenge'
    ],

    // Explanatory page shown to blocked and rate-limited browsers
    'block_page' => [
        'enabled' => env('VISITOR_BLOCK_PAGE', true),
        'view'    => 'laravel-visitor::blocked',
        'contact' => env('VISITOR_BLOCK_CONTACT'),
    ],

    // Altcha human verification (requires grantholle/laravel-altcha + ALTCHA_HMAC_KEY)
    'challenge' => [
        'enabled'         => env('VISITOR_CHALLENGE', true),
        'path'            => 'visitor-verify',
        'expires'         => env('VISITOR_CHALLENGE_EXPIRES', 120), // seconds
        'pass_duration'   => env('VISITOR_CHALLENGE_PASS', 720),    // minutes
        'escalate_after'  => 20,
        'escalate_window' => 10, // minutes
        'script_url'      => 'https://cdn.jsdelivr.net/npm/altcha/dist/altcha.min.js',
    ],

    // Paths that bypass probe/404-rate/fingerprint-rate blocking (supports wildcards)
    'allow_paths' => [
        // 'feed.xml',
    ],

    // Verify legitimate search engine bots via rDNS and published IP lists
    'verified_crawlers' => [
        'enabled'   => env('VISITOR_VERIFIED_CRAWLERS', true),
        'cache_ttl' => env('VISITOR_CRAWLER_CACHE_TTL', 1440), // minutes per IP
        'ip_lists'  => [
            'https://raw.githubusercontent.com/hexydec/ip-ranges/main/output/crawlers.json',
        ],
    ],

    // Retention period for visit records
    'pruning' => [
        'enabled' => true,
        'days'    => env('VISITOR_PRUNE_DAYS', 90),
    ],
];
```

## What Gets Recorded

Each visit record stores:

| Column | Description |
|---|---|
| `url` | Full URL |
| `path` | URL path (indexed) |
| `query` | Query string |
| `referrer` | Full referrer URL |
| `referrer_domain` | Referrer domain only (indexed) |
| `ip_address` | Visitor IP (nullable — off by default) |
| `country` | ISO 3166-1 alpha-2 country code |
| `city` | City name |
| `device_type` | `desktop`, `mobile`, or `tablet` |
| `browser` | Browser name |
| `os` | Operating system |
| `user_agent` | Raw User-Agent string |
| `header_fingerprint` | Hash of request headers for bot fingerprinting |
| `bot_name` | Bot/crawler name (null for human visits) |
| `is_blocked` | `true` when the record is a logged blocked request |
| `is_verified` | `true` for rDNS-verified crawlers (Google, Bing, etc.) |
| `is_user` | `true` when an authenticated user was present |
| `user_id` | Auth user ID (nullable — off by default) |
| `session_id` | Session ID for unique visitor counting (indexed) |
| `created_at` | Timestamp (indexed) |

Blocked visit records (`is_blocked = true`) are excluded from all normal queries via a global scope on the `Visit` model. They are only visible in the raw table or when explicitly calling `withoutGlobalScope('exclude_blocked')`.

## GDPR Considerations

By default this package does not track personal data, but does have the option to store IP addresses, Geolocation, and user IDs, which are personal data under GDPR. Depending on your jurisdiction and use case you may need user consent before tracking, or you may want to avoid storing personal data altogether.

### Default behaviour (consent-free)

Out of the box, `anonymous = true` and `store_ip = false`, so no personal data is stored. Records contain only path, referrer domain, device type, browser, OS, and session ID — none of which are personal data on their own. No consent mechanism is required.

If you want to opt in to storing user IDs and IP addresses (for richer analytics), set these in your `.env`:

```env
VISITOR_STORE_IP=true
```

```php
// config/visitor.php
'anonymous' => false,
'store_ip' => true,
```

When storing personal data you are responsible for obtaining user consent and disclosing this in your privacy policy.

### Right to erasure

To delete all visit records linked to a specific user (GDPR Article 17):

```bash
# By user ID
php artisan visitor:forget {userId}

# By session ID (for anonymous visitors)
php artisan visitor:forget --session={sessionId}

# By IP address
php artisan visitor:forget --ip={ipAddress}
```

Safe to call from your app's user deletion flow:

```php
Artisan::call('visitor:forget', ['userId' => $user->id, '--force' => true]);
```

### Data retention

Set a retention period and schedule the prune command so old records are automatically removed:

```php
// config/visitor.php
'pruning' => ['enabled' => true, 'days' => 90],
```

```php
// routes/console.php
Schedule::command('visitor:prune')->daily();
```

## Testing

```bash
composer test
```

## Changelog

Please see [CHANGELOG](CHANGELOG.md) for more information on what has changed recently.

## Contributing

Please see [CONTRIBUTING](CONTRIBUTING.md) for details.

## Security Vulnerabilities

Please review [our security policy](../../security/policy) on how to report security vulnerabilities.

## Credits

- [RPillz](https://github.com/RPillz)
- [All Contributors](../../contributors)

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.
