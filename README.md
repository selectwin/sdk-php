# selectwin/sdk (PHP)

Official **Selectwin** PHP SDK — payments (credit card, PIX, boleto),
subscriptions, wallets, webhooks and more.

> Status: **early / work in progress** (`0.1.0`). Generated core (openapi-generator,
> Guzzle) + a hand-written DX shell (typed exceptions, retries, idempotency,
> pagination, webhook verification).

```bash
composer require selectwin/sdk
```

## Quickstart

```php
use Selectwin\SelectwinClient;
use Selectwin\Exception\CardException;

$sw = new SelectwinClient(getenv('SELECTWIN_API_KEY')); // sk_test_… / sk_live_…

// Create a PIX transaction (amounts in cents). Pass an array or a generated model:
$tx = $sw->transactions->create([
    'amount' => 9990,
    'payment' => ['method' => 'pix', 'currency' => 'BRL'],
]);

// id / id+body aliases
$one = $sw->transactions->retrieve('tra_…');
$sw->subscriptions->pause('subs_…');

// Typed exceptions — branch on the class / getSelectwinCode(), never the message
try {
    $sw->transactions->create([/* … */]);
} catch (CardException $e) {
    echo $e->getDisplayMessage(), $e->isReversible(); // buyer-facing + retryable
}
```

Every resource exposes **Concise aliases** (`create`, `retrieve`, `update`, `list`,
`delete`, plus verbs like `$sw->subscriptions->pause('subs_…')`). The full generated API is
always reachable via `->raw()`:

```php
$sw->transactions->raw()->createTransaction($request);
```

### Pagination

Top-level `list()` returns a `Paginator` — iterate every item across pages, grab the first
page, or collect into an array:

```php
foreach ($sw->transactions->list(['limit' => 100]) as $tx) {
    // every transaction across all pages
}

$firstPage = $sw->transactions->list(['limit' => 20])->first(); // page object (getData(), getHasMore())
$some = $sw->customers->list()->toArray(500);                    // collect, optionally capped
```

### Acting as a sub-account (marketplace)

A marketplace platform runs an operation as one of its sub-accounts with a client bound to it. The bound
client sends the `X-Selectwin-Account` header with your platform key; it shares the original client's
connection, and the original client is left as it was:

```php
$tx = $sw->withAccount('bus_…')->transactions->retrieve('tra_…');

// or bind at construction
$sub = new SelectwinClient(getenv('SELECTWIN_API_KEY'), ['account' => 'bus_…']);
```

The header goes **only on the operations that declare it** in the API reference. The others never send it:
`$sub->marketplace->…`, `utils`, `simulators`, the public pricing and the tokenization calls run as the
platform itself. A value you pass explicitly wins over the bound one: the last `$account` argument
(`$sw->transactions->retrieve('tra_…', 'bus_…')`), or `x_selectwin_account:` on the pass-through methods.
`withAccount()` accepts only a sub-account id (`bus_` + letters and digits) and throws
`InvalidArgumentException` otherwise.

### Webhooks

```php
// $rawBody MUST be the exact bytes received (do not re-serialize)
$event = $sw->constructEvent(
    $rawBody,
    $_SERVER['HTTP_X_SELECTWIN_SIGNATURE'] ?? null,
    getenv('SELECTWIN_WEBHOOK_SECRET'), // whsec_…
);
if ($event->type === 'transaction.approved') {
    $object = $event->object;
}
```

`Selectwin\WebhookEvents::ALL` is the authoritative catalog; `WebhookEvents::isValid($type)`
validates a value. `$sw->webhooks` also manages endpoints/events/dispatches.

## What the SDK adds over the raw generated client

The package is a **generated core** (from the OpenAPI v2.0.0 spec, namespace `Selectwin\Api`
/ `Selectwin\Model`) + a **hand-written DX shell**:

- **Typed client** — `new SelectwinClient($key)` → `$sw->transactions`, `$sw->subscriptions`, …
- **Concise aliases** per resource accepting an array or a generated model; `->raw()` for
  the full generated surface.
- **Typed exceptions** by HTTP status / `error.code`: `CardException` (402,
  `getDisplayMessage()`/`isReversible()`), `ValidationException` (`getParams()`),
  `RateLimitException` (`getRetryAfter()`), `AuthenticationException`, `PermissionDeniedException`,
  `NotFoundException`, `ConflictException`, `ApiErrorException`, `ApiConnectionException`.
- **Auto-retries** (429/5xx/network) with backoff honouring `Retry-After` (Guzzle handler stack).
- **Idempotency** — an `X-Idempotency-Key` is added to every mutation, and every retry of it carries the SAME key, so
  a retried charge, refund or withdrawal is never applied twice.
- **Safe paths** — a path parameter of `.` or `..` is refused before the request is sent (it would reach another
  endpoint), and redirects are not followed (the API never redirects).
- **Pagination** — `Paginator` (iterate, `first()`, `toArray()`, `pages()`).
- **Webhook verification** — `constructEvent` (HMAC-SHA256 of the raw body, constant-time).

Auth is the `selectkey` header; the environment (sandbox/production) is resolved from the key
prefix (`sk_test_` / `sk_live_`).

## Architecture

```
lib/                       # openapi-generator core (Selectwin\Api, \Model, Configuration…) — synced; DO NOT edit
src/
  SelectwinClient.php      # the client — wires Configuration + Guzzle into every resource
  Resource/                # GENERATED resource wrappers (gen_resources.php) — DO NOT edit
  Exception/Exceptions.php # typed exception hierarchy + ErrorFactory
  Http/ClientFactory.php   # Guzzle handler stack (retries) + idempotency middleware
  Pagination/Paginator.php
  Webhook/                 # WebhookSignature (constructEvent) + Event
  WebhookEvents.php        # GENERATED Event Catalog
```

`lib/` and `src/` share the `Selectwin\` namespace via two PSR-4 directories. Cross-cutting
concerns are injected once into the Guzzle client + `Configuration`, so every endpoint inherits
them and new endpoints work automatically on regen.

## Development

```bash
composer install
php scripts/sync_core.php          # copy the generated core into lib/ (from selectwin-sdks)
php scripts/gen_resources.php      # regenerate src/Resource/*
php scripts/gen_webhook_events.php # regenerate src/WebhookEvents.php
vendor/bin/phpunit --testsuite unit
SELECTWIN_SANDBOX_KEY=sk_test_... vendor/bin/phpunit --testsuite integration
```

## Publishing (Packagist)

Packagist serves versions straight from git tags — nothing is uploaded. One-time setup:

1. Sign in to <https://packagist.org> with GitHub and **Submit** the repo URL
   (`https://github.com/selectwin/sdk-php`). Packagist installs a webhook so every
   pushed tag becomes a new version automatically.
2. `git tag v0.1.0 && git push origin v0.1.0`.

`.github/workflows/release.yml` runs the test suite on each tag and (optionally, if the
`PACKAGIST_USERNAME` / `PACKAGIST_API_TOKEN` secrets are set) pings Packagist to refresh
immediately — otherwise it relies on the webhook.

## Roadmap

- Packagist release (above) once the API stabilises; a Laravel package (`selectwin/laravel`) on top.
