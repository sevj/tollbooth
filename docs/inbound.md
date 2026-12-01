# Inbound

Everything partners send that is not a call to one of your APIs: webhooks, files dropped on an SFTP
server or in a bucket, mails with attachments. The module is optional and off by default; an
API-only application changes nothing.

Each **source** is declared in configuration. Each item it receives becomes a **reception**: its raw
content is kept, it is deduplicated, then handled by your code after the partner got its answer.
Anything that failed can be handled again from the kept original.

## Install

```bash
composer require doctrine/dbal league/flysystem symfony/messenger
```

- Doctrine DBAL stores the receptions (`tollbooth_inbound_reception`, `tollbooth_inbound_attempt`,
  `tollbooth_inbound_source_state`). Create them with `bin/console tollbooth:inbound:setup` (or `switchyard:setup`
  for every Switchyard product), or put the output of `--dump-sql` in a migration.
- Flysystem keeps the raw contents, and reads partners' storages. Add the adapter of each storage you
  read: `league/flysystem-sftp-v3`, `league/flysystem-async-aws-s3` or `league/flysystem-aws-s3-v3`. It is not
  needed when every source keeps its contents in the database and none reads files (see *Where contents are kept*).
- Messenger is optional: route `Tollbooth\Inbound\Messenger\HandleReception` to a transport so handling
  happens in a worker. Without a transport, handling runs during the request or the poll.

```yaml
framework:
  messenger:
    transports:
      tollbooth_inbound: '%env(MESSENGER_TRANSPORT_INBOUND_DSN)%'
    routing:
      Tollbooth\Inbound\Messenger\HandleReception: tollbooth_inbound
```

## Configuration

```yaml
tollbooth:
  inbound:
    enabled: true
    connection: default                 # DBAL connection name or service id
    storage: ~                          # FilesystemOperator service keeping raw contents; a local folder when empty
    local_directory: '%kernel.project_dir%/var/tollbooth/inbound'
    retention: { content: 30 days, receptions: 90 days }

    sources:
      payments:                         # lower-case slug: [a-z][a-z0-9_-]*
        channel: webhook
        partner: paybox                 # the partner key, the same in every Switchyard product; defaults to the name
        path: /hooks/payments
        verify:
          type: hmac
          header: Pay-Signature
          secret: '%env(PAYMENTS_WEBHOOK_SECRET)%'
          scheme: timestamped           # plain | timestamped ("t=…,v1=…", signing "timestamp.body")
          tolerance: 300
        event_id: id                    # JSON path ("data.id") or "header:X-Event-Id"
        deduplicate: { by: either, within: ~ }   # see "Duplicates" below
        contents: filesystem            # or database: see "Where contents are kept"
        max_hold: 1 hour                # a reception held longer fails, see "Held receptions"
        handler: App\Billing\PaymentEventsHandler

      carrier_acks:
        channel: files
        partner: carrier
        storage: carrier.sftp           # a FilesystemOperator you declare
        path: /inbox
        pattern: 'ack-*.csv'
        stable_for: 60 seconds
        after: { move_to: /inbox/done } # move_to | delete | leave
        poll_every: 5 minutes
        handler: App\Shipping\CarrierAckHandler

      price_lists:
        channel: mailbox
        partner: supplier
        mailbox: { dsn: '%env(SUPPLIER_IMAP_DSN)%', folder: INBOX }
        from: ['*@supplier.example']
        subject: '/^price list/i'
        attachments: '*.csv'
        after: { move_to: Processed }   # move_to | flag | delete | leave
        handler: App\Purchasing\PriceListHandler
        retention: { content: 7 days }
```

Every source needs a `handler`: a service implementing `InboundHandlerInterface`.

## Handling

```php
use Tollbooth\Inbound\InboundHandlerInterface;
use Tollbooth\Inbound\Reception;
use Tollbooth\Inbound\ReceptionContent;
use Tollbooth\Inbound\UnreadableReception;

final readonly class CarrierAckHandler implements InboundHandlerInterface
{
    public function handle(Reception $reception, ReceptionContent $content): void
    {
        $stream = $content->stream();             // or $content->contents()
        // $reception->metadata['name'], ['path'], ['from'], ['subject'], ['header.x-…']…
        throw new UnreadableReception('No header line.'); // quarantined, waits for a person
    }
}
```

| State | Meaning |
| --- | --- |
| `received` | kept, waiting for its handler |
| `handled` | the handler returned |
| `failed` | the handler threw; under Messenger, its retry strategy applies first |
| `held` | the handling said "try again later" (a `RetryLaterFailure`); handled again at its time, see below |
| `quarantined` | the handler threw `UnreadableReception` |
| `duplicate` | same external id or same content as an earlier reception of the source; kept for the record, not handled, no content |
| `rejected` | refused at the gate (signature, address, size); never handled, no content |

Every attempt is recorded with its duration and error. `tollbooth:inbound:replay <id>` handles a
failed, quarantined, held or handled reception again from its kept original.

### Held receptions

When the handling throws switchyard-contracts' `RetryLaterFailure` (the exception or one of its previous), the
reception is not failed but **held**: Fluxx says so when the workflow a source starts, or a handler starts, is already
running on the same object (its lock conflict), and Signalbox when a partner asked to wait.

- The reception keeps its reason and the time to try again (`heldReason`, `heldUntil`) and the time it started waiting
  (`heldSince`, kept across holds). The attempt is in its history; it is not a failure: no failure signal, and
  Messenger's retry strategy is not used.
- `tollbooth:inbound:resume` hands the held receptions whose time has come to their handling. Headway runs it every
  minute (task `tollbooth.inbound_resume`); without Headway, run it from cron every minute. A held reception is thus
  handled again up to a minute after its time.
- A reception still told to wait once `max_hold` (per source, `1 hour` by default) has passed since `heldSince` fails,
  with the reason: the failure signal goes out and it can be replayed.
- The health of the source warns when receptions are held for more than half their `max_hold`: what they wait for
  does not end.

### Duplicates

By default a reception is a `duplicate` when an earlier one of its source (in any state but `duplicate` and
`rejected`) has the same external id or the same content, for the whole retention. A source chooses otherwise:

```yaml
deduplicate:
    by: either        # either (default) | external_id | content | none
    within: ~         # "10 minutes": compare only with the receptions of that last period
```

- `external_id`: the event id, file name or Message-ID only; a reception without one is never a duplicate. A webhook
  source needs an `event_id` for it (the build fails otherwise).
- `content`: the fingerprint only.
- `none`: every reception is handled, for senders whose identical messages are separate events (a "this contact
  changed" notification sent at each change).
- `within` absorbs a sender's immediate retries without refusing a real resend later.

## Webhooks

Each webhook source gets a route at its `path`, outside the API groups: no envelope, no consumer, no
OpenAPI. In order:

1. a body over `max_body_size` (1 MiB) is rejected with **413**;
2. an address outside `verify.allowed_ips` is rejected with **403**;
3. the verification runs: `none`, `hmac` (`header`, `secret`, `algorithm` sha256/sha512/sha1, `encoding`
   hex/base64, `prefix` such as `sha256=`, `scheme`, `tolerance`), or `provider` (`service`: a host
   `InboundVerifierInterface`); a refusal answers **401** and is kept as `rejected` with the reason;
4. the event is kept and answered **202** `{"reception": "…", "duplicate": false}`, or **200** with
   `"duplicate": true` when it was already received, so the partner stops retrying.

Headers are kept, except `Authorization`, `Cookie`, `Proxy-Authorization`, `X-Api-Key` and the signature
header, which read `[redacted]`.

With [monitoring](monitoring.md#webhook-calls) enabled, every call is counted as an API call is, refusals
included. The page of a webhook source then has the figures of an endpoint page (calls, p50, p95, error
rate, refused calls over the chosen range) and a **Statistics** tab with the latency, the status codes,
the refusals grouped by reason and the latest calls.

### Declaring a webhook on its handler

A webhook can also be declared where it is handled, as an API endpoint is with `#[Endpoint]`: put
`#[Webhook]` on the handler class. It becomes a source exactly like one under `tollbooth.inbound.sources`,
with the same defaults, checks, route, health check and screens.

```php
use Tollbooth\Inbound\Attribute\Webhook;
use Tollbooth\Inbound\InboundHandlerInterface;
use Tollbooth\Inbound\Reception;
use Tollbooth\Inbound\ReceptionContent;

#[Webhook(
    '/hooks/payments',
    partner: 'paybox',
    verify: ['type' => 'hmac', 'header' => 'Pay-Signature', 'secret' => '%env(PAYMENTS_WEBHOOK_SECRET)%', 'scheme' => 'timestamped'],
    eventId: 'id',
    expect: '10 minutes',
)]
final readonly class PaymentEventsHandler implements InboundHandlerInterface
{
    public function handle(Reception $reception, ReceptionContent $content): void
    {
        // ...
    }
}
```

- The source is named after the class, in snake_case and without its `Handler` suffix
  (`payment_events`), or `name:`.
- The arguments are the keys of the configuration: `path`, `name`, `partner`, `verify` (a string or the
  same map), `eventId` (`event_id`), `expect` (`'6 hours'` for `{every: 6 hours}`, or the same map),
  `maxBodySize` (`max_body_size`), `retention`, `outcomes`, `deduplicate` (the same map), `maxHold` (`max_hold`).
- Values may hold `%env()%` and `%parameter%` placeholders: keep secrets in environment variables.
- The class must implement `InboundHandlerInterface` and be an autoconfigured service (the default
  `config/services.yaml` of a Flex application is enough), and `tollbooth.inbound` must be enabled.
- A name or a path already taken by another source fails the build.

Files and mailbox sources stay in the configuration: a storage, credentials and a polling rhythm belong
to each environment, not to the code.

## Files

A files source reads `path` in its `storage` (non recursive unless `recursive: true`) and keeps the files
matching `pattern`. A file changed less than `stable_for` ago is still being written: it waits for the
next poll. Each file is streamed into the inbound storage, then:

- `move_to: /done`: moved there (a name already taken gets the reception id as prefix);
- `delete`: deleted from the partner's storage;
- `leave`: left in place, and known by its path, size and date; it is read again only once it changes.

The same content under another name is a `duplicate`.

## Mailboxes

A mailbox source reads an IMAP folder with Tollbooth's own client: no PHP extension, no extra library.
The DSN is `imaps://user:password@host:993` (TLS), `imap://…:143` for a local test server only, and
`?verify_peer=0` accepts a self-signed certificate. Encode `@` in the user as `%40`.

- `from` (shell patterns on the address) and `subject` (a regular expression) filter the mails. The sender
  is not authenticated: anyone can write a `From:` header, so treat it as a sorting rule, not a check.
- With `attachments: '*.csv'`, each matching attachment is a reception: your handler gets the CSV, with
  the mail's `from`, `subject`, `message_id` and `date` in the metadata. A mail without a matching
  attachment is left alone. Without `attachments`, each whole mail is a reception (`message/rfc822`):
  `Tollbooth\Inbound\Mail\MailMessage::parse($content->contents())` gives its headers, text and
  attachments.
- After: `move_to: Processed` (created when missing; copy and delete on servers without MOVE),
  `flag` (marked seen, and only unseen mails are read), `delete`, or `leave` (known by `Message-ID`, but
  every mail is read again at each poll: prefer the others).

## Polling

`tollbooth:inbound:poll [source] [--limit=100]` reads the files and mailbox sources, one poll at a time
per source (Symfony Lock when the host has it), and records each poll for the health checks. With
`sevj/switchyard-contracts` installed, each polled source is a recurring task on its `poll_every`, and
`tollbooth:inbound:prune` one at 04:00, so Headway runs them; without Headway, run the commands from a
crontab.

## Pull sources

By default each reception is handled as it arrives, by a handler or a workflow. With `pull: true`, a
source's receptions wait instead, to be read in batches by a workflow step: events that come in numbers
and need no immediate reaction, a folder of files read once an hour. Receiving does not change (the
webhook still answers at once, the files and mails are still polled); only the handling does.

```yaml
tollbooth:
  inbound:
    sources:
      supplier_orders:
        channel: files
        storage: app.supplier_storage
        path: /orders
        pull: true
```

A pull source has no `handler` nor `workflow` of its own; `#[Webhook(..., pull: true)]` declares one on
any class. The receptions are offered through `Switchyard\Contracts\Inbound\ReceptionFeedInterface`
(switchyard-contracts ^1.4), tagged `switchyard.reception_feed`, which Fluxx reads:

1. a run **claims** up to N receptions of the source, oldest first, for a lease: they are `claimed` and
   offered to no one else; it can **renew** the lease;
2. it **opens** each content as a stream, and **fails** the ones it cannot use as it goes;
3. at its end it **finishes**: what it still holds is `handled` (with the source's outcomes published),
   or `failed` when the run failed. A cancelled run **releases** them untouched.

A lease that ends without a finish (a worker killed mid-run) gives the receptions back: the next claim
takes them again, and the pruner never drops the content of a claimed reception. Replaying a failed or
handled pull reception puts it back in the queue of the next run. The source's health warns when its
oldest waiting reception is older than three times `poll_every`, at least an hour: "12 receptions
waiting for 3 h: is the workflow that reads them scheduled?".

## Deferred outcomes

Some receptions answer a send of ours: an acknowledgement file next to the file we dropped, a provider's
delivery report for a mail. With `outcomes` on the source, each reception dispatches
`Switchyard\Contracts\Outcome\DeferredOutcome` events (`sevj/switchyard-contracts` ^1.3) through the
host's event dispatcher. Signalbox listens and attaches them to its sends; without it, nobody listens,
and the host can listen itself.

```yaml
      carrier_acks:
        channel: files
        partner: carrier
        storage: carrier.sftp
        path: /inbox
        pattern: 'ack-*.csv'
        outcomes:
          reference: '/^ack-(?<reference>.+)$/' # ack-orders-0109.csv answers orders-0109.csv
          reader: App\Inbound\CarrierAckReader  # one outcome per line
      mail_events:
        channel: webhook
        path: /hooks/mail-events
        outcomes: { kind: message, reference: 'json:message_id', status: succeeded }
```

- `reference`: where the send's reference is. It is either a regular expression on the file or
  attachment name (its `reference` group, or else its first group) or a JSON path into the body
  (`json:data.message_id`; angle brackets are stripped). What it must hold depends on the `kind` of
  the send:
  - `file`: the basename of the dropped file (the default for files sources);
  - `message`: the Message-ID without angle brackets, or the X-Signalbox-Send id;
  - `call`: the partner's job id.
- Without a `reader`, the whole reception is one outcome with `status` (default `succeeded`). When no
  reference is found, it publishes none.
- A `reader` implements `Tollbooth\Inbound\Outcome\OutcomeReaderInterface` and builds each outcome
  with the `OutcomeDraft` it receives. The draft already holds the partner, the kind, the reference and
  the reception as evidence:

```php
final class CarrierAckReader implements OutcomeReaderInterface
{
    public function read(Reception $reception, ReceptionContent $content, OutcomeDraft $draft): iterable
    {
        foreach (array_slice(explode("\n", trim($content->contents())), 1) as $line) {
            [$order, $status, $reason] = explode(';', $line) + [null, null, null];
            yield 'OK' === $status
                ? $draft->outcome(OutcomeStatus::Succeeded, item: $order)
                : $draft->outcome(OutcomeStatus::Failed, item: $order, reason: $reason, code: $status, permanent: true);
        }
    }
}
```

- A source can have outcomes and also a handler or a workflow. The handler runs first, then the
  outcomes are published. A reader throwing `UnreadableReception` quarantines the reception.
- The number of outcomes dispatched is kept in the reception's metadata (`outcomes`).
- A replay dispatches the same outcomes again, with the same `DeferredOutcome::key()`, so listeners
  deduplicate on it.

## Expectations and health

Each source has a health check, `inbound.<source>`, on Tollbooth's health report, the Switchyard suite's
health page and so in Flagman's rules. It reports the worst of:

| Problem | Status |
| --- | --- |
| The expectation is missed after its grace | critical |
| The expectation is late, within its grace | warning |
| The last poll failed, or no poll for three `poll_every` periods | critical |
| `credentials_expire_at` is past or within 7 days | critical |
| `credentials_expire_at` is within 30 days | warning |
| 5 or more deliveries refused in the last hour (a rotated secret?) | critical |
| Receptions failed or quarantined in the last 24 h | warning |

```yaml
      carrier_acks:
        expect: { schedule: '0 8 * * 1-5', grace: 30 minutes, timezone: Europe/Paris } # one file by 8:00 on weekdays
        credentials_expire_at: '2027-03-31'                                            # the SSH key they gave us
      payments:
        expect: { every: 6 hours }                                                     # at least one event per 6 h
```

- `every`: at least one reception (duplicates count, refused ones do not) in each period since the last
  one. Until the first one arrives, the source is late.
- `schedule`: a cron expression (`dragonmantank/cron-expression`); a reception is due between two of its
  times. One received after the time, but before the check, still counts.

## Where contents are kept

What a source receives is kept as it came, so a reception can be handled again (replay, a held reception going on)
after its first attempt. Each source chooses where:

```yaml
tollbooth:
    inbound:
        storage: ~                     # the Flysystem storage of the "filesystem" sources: a local folder when empty
        local_directory: '%kernel.project_dir%/var/tollbooth/inbound'
        sources:
            hubspot:
                channel: webhook
                path: /api/webhook
                contents: database     # filesystem (default) | database
```

| `contents` | Kept in | Choose it for |
| --- | --- | --- |
| `filesystem` (default) | `inbound.storage`, or `local_directory` when no storage is given | files and mail attachments, anything large: streamed, never loaded whole |
| `database` | the table `tollbooth_inbound_content`, on the inbound connection | small payloads such as webhooks: backed up and shared with the receptions, nothing to mount |

- The local folder belongs to one machine and is lost when a container is rebuilt: with several machines, or a
  deploy that replaces the container, give `storage` a shared Flysystem storage (S3, a shared volume) or switch the
  sources that only receive webhooks to `contents: database`.
- A `database` content is read whole when it is handled or replayed: keep it for payloads within `max_body_size`.
- Each content's path says where it is (`database:<source>/…` in the database): changing a source's `contents` keeps
  the contents it already kept readable, and only the new ones go to the other place.
- `switchyard:setup` (or `tollbooth:inbound:setup`) creates the table. Pruning deletes database contents as it
  deletes files, after `retention.content`.

## Retention

`tollbooth:inbound:prune` deletes contents older than `retention.content`, then receptions older than
`retention.receptions`, per source. Contents are what replays need; shorten them when partners send
personal data.
