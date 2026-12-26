# Webhooks

Teamleader can call your application when something happens: an invoice is
booked, a payment is registered, a deal is won. Since v3.8 the SDK receives
those calls for you:

- **One route serves every connection.** Each connection gets its own URL,
  with a token in it, so a delivery always arrives on the right connection.
- **Every delivery is a Laravel event**: `WebhookReceived` for all of them,
  plus a typed event per type (`InvoiceBooked`, `DealWon`, …).
- **Forged and misrouted calls do nothing**: a wrong token or an event from
  another Teamleader account is refused and logged.
- **The answer is immediate.** The delivery is stored and queued, and your
  listeners run on a worker.
- **`teamleader:webhooks:sync`** registers the types you want on every
  connection, and cleans up after itself.

## Setting up

### 1. The route

```php
// routes/api.php (or routes/web.php — the route is outside CSRF protection)
Route::teamleaderWebhooks('/webhooks/teamleader');
```

This adds one `POST` route, `/webhooks/teamleader/{connection}/{token}`. You
never type the token: `teamleader:webhooks:sync` registers the right URL per
connection, and `Teamleader::connection('brand-a')->webhookUrl()` returns it.

### 2. The table

```bash
php artisan migrate
```

Creates `teamleader_webhook_receipts`: every delivery and what became of it
(see [Receipts](#receipts)).

### 3. The types

```php
// config/teamleader.php
'webhooks' => [
    'types' => [
        'invoice.booked',
        'invoice.paymentRegistered',
        'invoice.paymentRemoved',
    ],
],
```

A connection that needs other types gets its own list:

```php
'webhooks' => [
    'types' => ['invoice.paymentRegistered'],
    'connections' => [
        'brand-a' => ['invoice.paymentRegistered', 'deal.won'],
        'archive' => [],   // nothing on this one
    ],
],
```

The accepted types are listed under **Accepted values** on the
[Webhooks reference page](../reference/other/webhooks.md).

### 4. Registering

```bash
php artisan teamleader:webhooks:sync --dry-run   # what would change
php artisan teamleader:webhooks:sync             # every connected connection
php artisan teamleader:webhooks:sync --connection=brand-a
```

Per connection, it registers the configured types on that connection's URL,
unregisters types that are no longer configured, and removes this
application's old URLs for the connection. Running it twice changes nothing
the second time, so it fits in a deploy script.

**It never touches a webhook it did not create.** Only URLs that start with
your webhook route are considered; anything else registered on the account
(Zapier, another application) is left alone.

Teamleader only calls `https` URLs. The URL comes from `APP_URL`; in
development, point `TEAMLEADER_WEBHOOKS_URL` at an https tunnel:

```dotenv
TEAMLEADER_WEBHOOKS_URL=https://abc123.ngrok.app/webhooks/teamleader
```

## Listening

```php
use McoreServices\TeamleaderSDK\Webhooks\Events\InvoicePaymentRegistered;

Event::listen(function (InvoicePaymentRegistered $event) {
    $event->connection;   // 'brand-a' — the connection whose URL was called
    $event->subjectId;    // the invoice's id
    $event->accountId;    // the Teamleader account that sent it

    $invoice = $event->sdk()->invoices()->info($event->subjectId);

    // …
});
```

Every event — `WebhookReceived` and the typed ones, all in
`McoreServices\TeamleaderSDK\Webhooks\Events` — carries:

| Property / method | |
|---|---|
| `connection` | The connection the delivery arrived on |
| `type` | `invoice.paymentRegistered` |
| `subjectType`, `subjectId` | What the event is about |
| `accountId` | The Teamleader account that sent it |
| `payload` | The delivery as received |
| `receiptId`, `receipt()` | Its row in `teamleader_webhook_receipts`, when receipts are kept |
| `sdk()` | The SDK for `connection` |
| `is(...$types)` | `$event->is('invoice.booked', 'invoice.sent')` |

The class name follows the type: `deal.won` → `DealWon`,
`contact.linkedToCompany` → `ContactLinkedToCompany`, `nextgenProject.created`
→ `NextgenProjectCreated`. Each has a `TYPE` constant.

`WebhookReceived` fires first, for every delivery — also a type the SDK does
not know yet. Listen to it for something that applies to all of them (an
audit, a cache to forget):

```php
use McoreServices\TeamleaderSDK\Webhooks\Events\WebhookReceived;

Event::listen(function (WebhookReceived $event) {
    Cache::forget("teamleader:{$event->connection}:{$event->subjectType}:{$event->subjectId}");
});
```

To see which types your listeners handle — and paste them into the config:

```bash
php artisan teamleader:webhooks:sync --suggest
```

### What Teamleader sends

Only this — never the record itself, never a timestamp or a delivery id:

```json
{
  "type": "deal.moved",
  "account": { "id": "acce644e-…", "type": "account" },
  "subject": { "id": "66e9efe4-…", "type": "deal" }
}
```

So **fetch what you need** with `info()`, and **make listeners safe to run
twice**: a delivery can arrive more than once, and a failed job is retried.
Updating your copy from what `info()` returns is safe by nature.

Webhooks are not a complete record of changes either: `subscription.updated`
fires for the subscription's own fields but not for its lines. Pair them with
a periodic re-sync.

## What the route does

1. **The token.** It is an HMAC of the connection name, keyed with
   `TEAMLEADER_WEBHOOKS_SECRET` or, when that is empty, `APP_KEY`. Nothing is
   stored. A wrong token is a `404`.
2. **The connection** must be configured — `404` otherwise.
3. **The payload** must have a `type` — `422` otherwise.
4. **The account.** `account.id` must be the connection's account: the one it
   is connected to, or its `expected_account_id` before the first connection.
   Another account is a `403`. A connection with neither accepts any account.
5. **Stored and queued**, and answered `200` at once.

A refused call stores and dispatches nothing. It is logged as a warning and
fires `McoreServices\TeamleaderSDK\Events\WebhookRefused` (`connection`,
`reason`, `ip`, and for an account mismatch `accountId` and
`expectedAccountId`).

### Duplicates

The payload has no delivery id, so two real `deal.moved` events for one deal,
minutes apart, look exactly alike. The SDK therefore does not drop "the same
payload seen before". It merges a delivery only into an identical one (same
connection, type and subject) **that is still waiting in the queue**: that job
has not run yet, and its listeners will fetch the current record anyway. Once
a job has started, the next identical delivery queues a job of its own.

A merged delivery answers `{"status": "merged"}` and its receipt says
`merged`. The lock uses the cache (`TEAMLEADER_WEBHOOKS_LOCK_STORE`, default
the default store) and expires after `TEAMLEADER_WEBHOOKS_PENDING_TTL` seconds
(600) if a job never runs.

### The queue

The job is `McoreServices\TeamleaderSDK\Webhooks\ProcessWebhook`, tried three
times. Run a worker; with `QUEUE_CONNECTION=sync` the listeners run inside the
request, and an exception in one becomes a `500` to Teamleader.

```dotenv
TEAMLEADER_WEBHOOKS_QUEUE=teamleader-webhooks
TEAMLEADER_WEBHOOKS_QUEUE_CONNECTION=redis
```

## Receipts

`McoreServices\TeamleaderSDK\Webhooks\WebhookReceipt` is an Eloquent model on
`teamleader_webhook_receipts`:

| Column | |
|---|---|
| `connection`, `type`, `subject_type`, `subject_id`, `account_id` | From the delivery |
| `payload` | As received |
| `status` | `received`, `merged`, `processing`, `processed` or `failed` |
| `attempts`, `error` | The job's attempts, and the last exception |
| `processed_at`, `created_at` | |

```php
WebhookReceipt::query()->forConnection('brand-a')->where('status', 'failed')->latest()->get();
WebhookReceipt::query()->forSubject($invoiceId)->get();
```

Receipts older than `TEAMLEADER_WEBHOOKS_KEEP_DAYS` (30) are removed by
`teamleader:webhooks:prune`, which the package schedules daily when the route
is registered. `0` keeps them for good; `TEAMLEADER_WEBHOOKS_RECEIPTS=false`
stores none.

## Rotating the key

Changing `APP_KEY` or `TEAMLEADER_WEBHOOKS_SECRET` changes every URL. Tokens
made with a key in `APP_PREVIOUS_KEYS` are still accepted, so deliveries keep
arriving until you run `teamleader:webhooks:sync`, which registers the new
URLs and removes the old ones. Renaming a connection works the same way.

## Commands

| Command | |
|---|---|
| `teamleader:webhooks:sync` | Register the configured types on every connected connection; `--connection=` (repeatable), `--dry-run`, `--suggest` |
| `teamleader:webhooks:list` | What is registered, and whose it is; `--connection=`, `--all`, `--json` |
| `teamleader:webhooks:prune` | Remove old receipts; `--days=` (scheduled daily) |

## Configuration

| Variable | Default | |
|---|---|---|
| `TEAMLEADER_WEBHOOKS_URL` | — | Public base URL when it is not the route's (`APP_URL`) — an https tunnel in development |
| `TEAMLEADER_WEBHOOKS_SECRET` | — | Key for the tokens; unset uses `APP_KEY` |
| `TEAMLEADER_WEBHOOKS_QUEUE` | — | Queue for the job; unset uses the default |
| `TEAMLEADER_WEBHOOKS_QUEUE_CONNECTION` | — | Queue connection for the job; unset uses the default |
| `TEAMLEADER_WEBHOOKS_LOCK_STORE` | — | Cache store for the duplicate lock; unset uses the default |
| `TEAMLEADER_WEBHOOKS_PENDING_TTL` | `600` | Seconds the duplicate lock lives if a job never starts |
| `TEAMLEADER_WEBHOOKS_RECEIPTS` | `true` | Store receipts |
| `TEAMLEADER_WEBHOOKS_KEEP_DAYS` | `30` | Days to keep receipts; `0` keeps them for good |

The types are set in `config/teamleader.php` under `webhooks.types` and
`webhooks.connections`.

## Testing your listeners

Fire the event the way the receiver would:

```php
use McoreServices\TeamleaderSDK\Webhooks\Events\InvoicePaymentRegistered;

Teamleader::fake(['invoices.info' => ['data' => ['id' => 'inv-1', 'payment_status' => 'paid']]]);

event(InvoicePaymentRegistered::fromPayload('brand-a', [
    'type' => 'invoice.paymentRegistered',
    'account' => ['id' => 'account-1', 'type' => 'account'],
    'subject' => ['id' => 'inv-1', 'type' => 'invoice'],
]));

Teamleader::connection('brand-a')->assertSent('invoices.info');
```

Or test the whole path with an HTTP request to the connection's URL:

```php
$this->postJson(Teamleader::connection('brand-a')->webhookUrl(), $payload)->assertOk();
```

## Registering by hand

The `webhooks()` resource is still there for anything the command does not
cover:

```php
Teamleader::webhooks()->list();
Teamleader::webhooks()->register('https://your-app.com/hook', ['invoice.booked', 'deal.won']);
Teamleader::webhooks()->unregister('https://your-app.com/hook', ['deal.won']);

Teamleader::webhooks()->getInvoiceEventTypes();   // invoice.* and incomingInvoice.*
```

Event types are checked against the specification before the request is
sent; an unknown type throws.

## Projects: "nextgen" event names

Webhook events for the current project system are named `nextgenProject.*`,
while the SDK resource is `projects()` and the API path is
`projects-v2/projects.*`. They are the same thing; see the
[Projects reference page](../reference/projects/projects.md).

`nextgenProject.assigned` and `nextgenProject.unassigned` fire when a user or
a team is assigned to or unassigned from a project. That includes automatic
assignment, for example when someone is assigned to one of the project's
tasks. The payload names the project, not the user or team.
