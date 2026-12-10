# Changelog

All notable changes to the **tollbooth** bundle are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and this project
adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html). See the *Versioning* section
of `README.md` for the definition of the public API.

## [Unreleased]

## [1.11.0] - 2026-12-10

### Added
- Tollbooth gives an **API** section to the suite's digests (Flagman), through switchyard-contracts'
  `Digest\DigestSectionProviderInterface`: the calls the APIs served over the period with their server and client
  errors, the calls refused for a quota and the p95, the endpoints called with the failing ones first, the deprecated
  endpoints still called with their removal date, and the consumers refused for their quota. A period without call is
  left out of the digest. It is registered when monitoring is on and switchyard-contracts 1.8 is installed.

## [1.10.0] - 2026-12-09

### Added
- With switchyard-kit 1.10, the suite's MCP server offers coding agents three Tollbooth tools, read-only and limited
  to what the dashboard shows: `tollbooth_list_endpoints` (each endpoint's calls, 4xx, 5xx, 429, error rate and p95
  over a window, those with server errors first and those never called last), `tollbooth_list_requests` (the calls,
  filtered by API, endpoint, consumer, status or duration, each with its `tollbooth:call:` reference) and
  `tollbooth_list_receptions` (each source's counts, then the receptions with their state, error and the work they
  started). They never return a header, a body, a query string, an address or a reception's content. The first two
  need `tollbooth.monitoring`, the third `tollbooth.inbound`; nothing to configure.

## [1.9.0] - 2026-12-06

### Added
- Every route Tollbooth adds carries the suite's route zone in its defaults: the application's endpoints `_zone: API`
  with the endpoint's group as `_subzone`, the webhooks `API` › `Webhooks`, and Tollbooth's own pages
  `Switchyard` › `Tollbooth`. A tool that groups the application's routes, such as Hotbox, files them there with
  nothing for the host to declare.
- With switchyard-contracts 1.7, the API call being served also names the API it belongs to as its origin
  (`tollbooth:api:{group}`, `CurrentOriginProviderInterface`), so what the call causes counts on that API's link.

### Changed
- With switchyard-kit's "Database tables" check registered, the health checks of the stored API keys and plans no
  longer compare their tables with their definition: that check already does it for every product, in one read of the
  database, and says which product is behind. They still read their tables, and still warn of an outdated table when
  Tollbooth runs without the kit's check. On the demo, this removes two schema reads every five minutes.
- Tollbooth's home page tells the day, in the form every Switchyard product now shares: the verdict with the day's
  API calls and receptions, the calls and receptions hour by hour since midnight with the failures in red (server
  errors for the APIs, failed or quarantined receptions; switchyard-ui's `sy_pulse()`), the endpoints failing and the
  inbound sources in trouble to handle (five, then a link to their screen; when there are none, whether the day's
  failures stay under the alert threshold or were replayed) and, under "Right now", the latest calls and receptions
  that came in. The calls of the day are read from the minutes already folded, the receptions grouped by hour in
  one query, and the latest calls and receptions in one query each: the last call is no longer read once per API.

### Upgrade notes
- The home page needs switchyard-ui 1.8 (`sy_pulse()`, `Switchyard\Ui\Chart\DayPulse`).

### Fixed
- The suite's pages that read the health of the inbound sources and the activity of the links (the general page,
  a partner, a Flagman rule, the yard plan) asked the database about each source and each API consumer in turn, and
  asked the same thing again within one request. The counts, the held and waiting receptions and the poll states are
  now read for every source at once, each answer is kept for the request, and when each consumer last called is read
  for a whole group at once.
- The consumers page reads the top consumers' calls by endpoint in one query for its flow, instead of two per
  consumer.
- The attention panel of an API map reads the two consumers it names and the number of the others, instead of every
  consumer of the endpoint it flags.
- The keys listed on an API map read the traffic of those keys only, not of every consumer of the API.
- The API map counts its consumers, over the period and the one before, in the database instead of reading the
  totals of each of them.
- The API map counts its active consumers per hour in the database, instead of reading every (hour, consumer) pair of
  the day.
- The yard plan reads the activity of the API consumers it draws only, not of every consumer of the group: an API
  with many anonymous or unlinked consumers no longer reads a row for each of them on every suite page.
- The last reception of every configured inbound source is read in one query, each source through its own subquery
  on the index, instead of one query per source on every page of the dashboard.
- The stored API keys are listed once per request, not once for the consumers' names and again for the dashboard.
- A page that reads one group of calls over two windows (the last hour and the last thirty days) reads the calls not
  yet folded into minutes once, instead of once per window, and a window two parts of a page ask for is read once.

## [1.8.1] - 2026-12-05

### Fixed
- A type the documentation cannot describe, such as a template type (`list<T>` in a generic class) or `mixed`, is the
  empty schema `{}`, which accepts anything. It used to be written `[]`, which is not a schema: validators refused the
  document and the documentation page showed nothing for the field.

## [1.8.0] - 2026-12-05

### Added
- The documentation describes what the code says. An endpoint's summary is the first paragraph of its class docblock
  and its description the rest, the `@param` lines of `__invoke()` describe its path and query parameters, and the
  docblock of a model property, or the constructor's `@param` line of a promoted one, describes the field. Until now
  the summary was the class name in words and nothing had a description. See `docs/openapi.md`, *Descriptions*.
- `#[Endpoint(summary: …, description: …)]` and `#[Query(description: …)]`, for a text that should not live in a
  docblock; they win over it.
- `docs.description` and `groups.<name>.description`: the introduction of the OpenAPI documents, in CommonMark.
- The dashboard shows these texts: the endpoint page under its title, every field of the request, the response and the
  models under its name.

### Fixed
- The QA is green again with the latest dependencies: the static analysis of PHPStan's latest version passes, and the
  home page test accepts the hidden language form switchyard-kit 1.8 adds to every page of the suite.

### Upgrade notes
- Nothing to do. An endpoint whose class has a docblock gets its first paragraph as its documentation summary
  instead of the class name: check that docblocks written for developers read well to API clients.

## [1.7.2] - 2026-12-04

### Changed
- Fewer queries on the inbound screens and on the suite's pages. Each source is read once per request, where the
  page, the menu and every partner's section used to read it again, two or three times each. The receptions and API
  calls other products name are read together (switchyard-kit 1.7.1), and the health checks run once when several
  parts of a page ask for them.
- Requires switchyard-kit 1.7.1.

## [1.7.1] - 2026-12-04

### Fixed
- The health findings on deprecated endpoints no longer run one query per deprecated endpoint: one query tells which
  were called, and only those have their consumers looked up.
- An API's map reads the calls of its keys in one query, and none when no key opens the API, instead of loading the
  whole consumer directory.

## [1.7.0] - 2026-12-01

### Added
- A reception, or an API call, that started a run in another product brings that run's traffic back to the source
  it came in by, or to the API it called (`LinkCauseResolverInterface`, tag `switchyard.link_cause_resolver`): with
  Fluxx 2.4, a source whose handler starts a workflow itself no longer stays "quiet" on the links screen.

## [1.6.0] - 2026-12-01

### Changed
- What an API call or a reception started in the other products shows each object with its product's mark, its
  name not repeated, and its state when its product gives one ("Started"), through switchyard-kit's `sy_object()`;
  a reception's started run too. A source read in batches by a workflow shows Fluxx's mark.

### Upgrade notes
- Requires switchyard-kit 1.6 and switchyard-ui 1.7; with switchyard-contracts installed, 1.6 or later.

## [1.5.0] - 2026-12-01

### Added
- Where a source keeps what it receives, per source: `contents: filesystem` (the default, as before: `inbound.storage`,
  a local folder when empty) or `contents: database` (a new table, `tollbooth_inbound_content`, next to the
  receptions), also on `#[Webhook]` (`contents`). The database suits small payloads such as webhooks: backed up and
  shared with the receptions, nothing to mount, and it survives a rebuilt container. Each content's path says where it
  is (`database:` for the database), so changing a source's `contents` keeps its earlier contents readable. Handling,
  replay and pruning work the same.
- Flysystem is only required when a source keeps its contents as files or reads a partner's storage: an application
  whose sources all keep their contents in the database no longer needs `league/flysystem`.

### Upgrade notes
- Run `bin/console switchyard:setup` (or `tollbooth:inbound:setup`): it creates `tollbooth_inbound_content`.

## [1.4.0] - 2026-12-01

### Added
- The inbound pages follow the receptions live, with the suite's live indicator (`sy_live()`, every 5 s, pause kept
  per tab): the overview (figures and sources), a source's page, webhook or not (its health, pipeline, latest calls
  and receptions) and the receptions list (its count and rows). A held reception is seen going on without reloading.

## [1.3.0] - 2026-12-01

### Added
- Held receptions. When handling a reception throws switchyard-contracts' `RetryLaterFailure` (or wraps one), such as
  Fluxx 2.2's lock conflict when the workflow it starts already runs on the same object, the reception is **held**
  instead of failed: new state `held`, with its reason, the time to try again and the time it started waiting. It is
  not a failure (no failure signal, Messenger's retry strategy not used). The new command `tollbooth:inbound:resume`
  hands the held receptions whose time has come back to their handling; Headway runs it every minute
  (`tollbooth.inbound_resume`). A reception held longer than its source's `max_hold` (`1 hour` by default) fails, with
  the reason. The receptions list and page show the state, its reason and the next try; a source's health warns when
  receptions are held for more than half their `max_hold`. The resume task takes each due reception back to
  `received` itself, so two resumes never hand the same one twice, and a leftover message does not handle a held
  reception before its time. Held receptions are never pruned, content included.
- Per-source deduplication: `deduplicate: { by: either | external_id | content | none, within: <duration> }`, also on
  `#[Webhook]` (`deduplicate`, `maxHold`). The default (`either`, the whole retention) is today's rule. `none` handles
  every reception, for senders whose identical messages are separate events; `within` only compares with the
  receptions of that last period. `by: external_id` on a webhook source without `event_id` fails the build.

### Upgrade notes
- Run `bin/console switchyard:setup` (or `tollbooth:inbound:setup`): the receptions table gets three nullable columns,
  `held_until`, `held_since` and `held_reason`.
- Without Headway, run `tollbooth:inbound:resume` from cron every minute when a handler or a workflow may say "try
  again later".
- Needs switchyard-ui 1.6 (the waiting notice).
- A host that implements `ReceptionStoreInterface` (it is `@internal`) adds `heldDue()` and `holding()`, and the new
  parameters of `original()`.

## [1.2.0] - 2026-12-01

### Changed
- What an API call or a reception started in the other Switchyard products (the Fluxx runs its handler launched,
  and now Signalbox calls and Flagman alerts once those products report them) comes from switchyard-kit's shared
  `CausedObjects`, the same source as the "Started" block on Fluxx's and Headway's pages. The list on the call and
  the reception looks as before; each object shows once, grouped by product.

### Upgrade notes
- Needs switchyard-kit 1.5.

## [1.1.1] - 2026-11-30

### Fixed
- With `rate_limit.doctrine_plans` on, an application set up with `switchyard:setup` limited no call: the command
  creates the plans table but leaves it empty, and an empty table meant no plan at all, so API keys could not even be
  given a declared plan (`There is no plan "pro". Known plans: none.`). While the table is empty, the plans declared
  under `rate_limit.plans` (with `default_plan` and `anonymous_plan`) now apply. The first plan saved or deleted from
  the dashboard copies them into the table before the change, so none disappears. `tollbooth:plan:setup` still seeds
  the table as before. The `plan_storage` health check reports an empty table with declared plans as ok; it still
  warns when the table is empty and nothing is declared.

## [1.1.0] - 2026-11-30

### Added
- Rate limits can be counted on Redis: set `tollbooth.rate_limit.redis` to a DSN (`'%env(REDIS_URL)%'`, connected
  lazily with Symfony's `RedisAdapter`) or to `{client: <service id>}` to reuse a `\Redis`, `\RedisCluster` or Predis
  client. Each limit of a call is then counted by one Lua script that Redis runs atomically: one round trip per
  limit instead of about four, no lock, and no increment lost between servers, so several servers share their
  counters with no lock store to set up. Windows slide: the previous window weighs by the share of it still within
  the last `w` seconds, so a consumer can no longer get twice its quota around a window boundary. A call given back
  because another limit refused it is decremented atomically, never below zero, and the keys
  (`tollbooth_rl:{…}:<window start>`) expire on their own. Needs `ext-redis` or `predis/predis`; the build stops
  with a message when a DSN is given without either.
- On Redis, the `RateLimit` header's `t` (and the problem's `reset`) is the number of seconds until the next call
  is accepted when `r` is 0, which is also `Retry-After`, and until the whole quota is back otherwise (up to twice the
  window, since a call weighs until the end of the next window). `r` is the number of calls accepted if made at once.
  The headers, their names and the problem body are unchanged.
- With Redis, the `rate_limit_storage` health check runs a one-line script and turns critical when Redis cannot be
  reached or refuses scripts; meanwhile calls go through uncounted and an error is logged, as with an unreachable
  cache pool. The health report's `rate_limit` fact reads `redis · sliding windows`. The dashboard hides the DSN,
  which may hold a password.

### Changed
- Without `rate_limit.redis`, nothing changes: counters stay in `rate_limit.cache_pool` under a lock, over fixed
  windows. The counter is chosen when the container is built, not on each call.

### Upgrade notes
- Nothing to do to keep counting as before. Setting `rate_limit.redis` starts every counter from zero: the calls
  already counted in the cache pool are not carried over, so for at most one window each consumer may make up to its
  quota again. Switch outside a busy hour if that matters.

## [1.0.0] - 2026-11-30

### Added
- `bin/console switchyard:setup` (switchyard-kit) creates and updates the tables of every Tollbooth feature that is
  on (API keys, plans, monitoring, inbound), each on its own connection, together with the other Switchyard
  products' tables. The feature commands (`tollbooth:api-key:setup`, `tollbooth:plan:setup`,
  `tollbooth:monitoring:setup`, `tollbooth:inbound:setup`) do the same for one feature, and the health checks
  that report an out-of-date table read the same pending changes.
- The suite's links (switchyard-contracts' experimental `Link`, drawn by switchyard-kit's yard plan), with no code
  to write: each source declares that its partner delivers to it, the Fluxx workflow it starts (`workflow`) and the
  sends its outcomes answer (`outcomes`: the Signalbox file channel of the same partner, or Signalbox for mails
  and calls). An API key gets two optional keys, `partner` (the Switchyard partner it belongs to) or `system` (the host's own system it is, from switchyard.systems),
  so its calls are drawn from that partner or system to the one API the key opens. Tollbooth tells what went
  through: the receptions of each source and the calls of each consumer tied to a partner, server errors counting
  as failures. A `#[Link]` on a handler or an outcome reader starts from the sources it serves, and
  `tollbooth:source:<name>` and `tollbooth:api:<group>` resolve to their pages.
- Alerts on the APIs, with monitoring and an alerting product such as Flagman: `tollbooth.api.errors` (server
  error rate of an endpoint, %), `tollbooth.api.latency` (its p95, ms) and `tollbooth.api.quota` (calls refused
  for a consumer's quota) are state types over the last 15 minutes, filtered by API, endpoint or consumer.
  An endpoint with fewer than 20 calls in that window is left out.
- A "Create an alert" link on the screens of an API, on an endpoint and on an inbound source, when an alerting
  product offers one (switchyard-kit's `sy_alert_rule_url()`, switchyard-contracts ^1.4). Needs that kit.
- A home page, now the dashboard's entry point (`<path>`) and the first item of its menu: one large sentence
  on how Tollbooth is doing. When something fails, it names the endpoints over the error threshold today, counting only server
  errors (a 401, 404 or 422 is the consumer's mistake; the map still counts them), and
  the inbound sources in trouble (a critical finding, or receptions to replay), each with its detail and time,
  and leads to their screen. Otherwise it names the last call or reception that came in. No figures: they
  stay on the screens. It refreshes itself (live indicator) and only links: nothing is done from it.
  `<path>/apis` stays the list of APIs.
- Pull sources: with `pull: true` (also on `#[Webhook]`), a source's receptions wait to be read in
  batches by a workflow step instead of being handled one by one. With switchyard-contracts ^1.4,
  `ReceptionFeed` implements `ReceptionFeedInterface` (tag `switchyard.reception_feed`): claim with a
  lease, renew, open the content as a stream, fail one by one, finish or release. New state `claimed`
  (columns `claimed_by` and `lease_until`: run `tollbooth:inbound:setup`). An ended lease gives the
  receptions back; a replay puts a pull reception back in the queue; health warns when receptions wait
  too long. See `docs/inbound.md`.
- `#[Webhook]` (`Tollbooth\Inbound\Attribute\Webhook`) declares a webhook source on the class that handles
  it, as `#[Endpoint]` declares an API endpoint. Its arguments are the configuration keys of a webhook
  source (path, partner, verify, event id, expectation, body size, retention, outcomes), with the same
  defaults and checks and `%env()%` placeholders. The source is named after the class unless `name:` is
  given. A name or a path taken twice fails the build. See `docs/inbound.md`.
- With monitoring on, every call to a webhook is recorded as an API call is, refusals included (401, 403,
  413), under the group `CallRecord::WEBHOOKS`. A query that names no group still reads the API calls
  only. The page of a webhook source shows the same figures as an endpoint page (calls, p50, p95, error
  rate, refused) and a Statistics tab with the latency, status codes, refusals and latest calls. The
  endpoint page and the webhook page draw them with the same components.

### Changed
- The stored columns follow the Switchyard storage conventions: dates are `utc_datetime_immutable` columns
  (PostgreSQL `timestamp`, MySQL `datetime`) in UTC instead of Unix timestamps, flags are booleans instead of
  0/1 `smallint`, and JSON is kept in `json` columns instead of `text`. Affected: `api_key` (`expires_at`,
  `created_at`, `test`, `scopes`, `allowed_ips`), `rate_limit_plan` (`updated_at`, `is_default`, `is_anonymous`,
  `limits`), `call` (`steps`, `limiters`) and the inbound tables (`received_at`, `handled_at`, `lease_until`,
  `metadata`, `started_at`, `replay`, `polled_at`, `last_success_at`). A call's `occurred_at` (milliseconds) and
  the `minute` buckets stay integers: they are the keys the monitoring queries sort and group on.
- `<prefix>inbound_attempt.reception_id` has a foreign key to its reception, deleted with it.
- Tollbooth's block of the suite's general page no longer shows its version, PHP, Symfony and the environment:
  they are shown once for every product in the suite's block (switchyard-kit `feature/overview`). The
  `/health` JSON and the facts of `HealthRunner` keep them.
- The dashboard's Health screen is gone, and so is its menu item: Tollbooth's health is its block of the
  Switchyard suite's general page (`/switchyard#tollbooth`, switchyard-kit's `ProductHealthDetailsProviderInterface`),
  where `<path>/health` leads with a 301. The block shows the checks with their duration (an inbound source's
  check links to its page), the findings as checks of their own (a warning, or for information), the number
  of APIs and inbound sources, the facts, and the `/live`, `/ready` and JSON report probes, which stay.
- **An API key opens one API.** `auth.api_keys.<name>.api` is required: the group the key opens, or
  `default` for the endpoints of no group; a key without it, or naming no declared group, stops the build.
  On another API the key is refused with a 403 (`This key gives access to the API shop, not to wholesale.`),
  recorded like any refusal; a consumer calling two APIs gets one key per API.
  `tollbooth:api-key:generate` takes `--api=<group>`, required; the dashboard's new key form asks for the
  API, and rotating or re-planning a key keeps it. Stored keys get an `api` column
  (`tollbooth:api-key:setup` adds it): a stored key without one is refused, reported critical by the health
  report (the `api_key_api` check, also for a key whose API is gone), and gets one from its consumer page (**Give it an API**). The consumers screen shows the API of
  each key and, narrowed to an API (`?api=`), lists the keys that open it and whoever else called it; the
  consumer page shows its API; each API's map lists the consumers of that API. `Consumer` carries `api`.
- The dashboard draws with switchyard-ui's building blocks: every table is a `sy-table` (cards on a phone
  instead of clipped columns), statuses and kinds are `sy-badge`, methods `sy-method`, bars `sy-bar-track` and
  `sy-progress`, dropdowns `sy-menu`, two-column pages `sy-split`, the API tabs links. What stays Tollbooth's
  own is prefixed `tb-`. The requests list drops the API's mount from paths and keeps the call detail in view;
  receptions are filtered like requests; duplicates are no longer faded; the consumer page shows the daily
  quota chart only for a plan with a day limit; configuration shows `null` rather than `~`, keys break at dots
  only; "unlimited" replaces "no cap"; health findings name endpoints by method and path. Needs the
  switchyard-ui release with the building blocks of the 2026-11-29 audit (sy-split, sy-method, sy-trail…).
- The requests screen shows the suite's live indicator (switchyard-ui `sy_live()`, needs switchyard-ui
  1.4: raise the constraint at release) instead of its "Live tail" button: new requests come every 5 s,
  on by default (a page of older requests opens paused), with the time of the last refresh, and a failed
  or lost connection is said and retried. The pause is kept for the tab.
- The dashboard no longer has an API selector. Each endpoint group is an API you open from the new
  **APIs** screen (`<path>/apis`, straight to the map when there is only one). Its screens sit under
  `<path>/apis/{group}`: map, endpoints, models, requests, changes, documentation and a new
  **Configuration** tab with the API's settings and the limits it adds to the plans. Consumers, inbound,
  health and configuration belong to no API and sit directly under `<path>`. The consumers screen counts
  the traffic of every API, and `?api=` narrows it to one.
- The addresses of 0.32 (`<path>/{group}/{screen}…`) redirect permanently to the new ones. Route names do
  not change.
- The configuration screen no longer shows the settings of the API that was selected. They moved to that
  API's Configuration tab.

### Upgrade notes
- Run `bin/console switchyard:setup` (or each feature's setup command, or put their `--dump-sql` output in a
  migration): the existing rows are converted in place, once, and the conversion is recorded in
  `switchyard_schema_version`. Attempts whose reception no longer exists are deleted first. On a large
  `<prefix>call` table, PostgreSQL rewrites the table while converting `steps` and `limiters`: run it outside
  peak hours. Code or reports that read these tables directly must read dates and booleans instead of
  numbers. Tollbooth requires switchyard-kit with `switchyard:setup`.

### Fixed
- An application with inbound sources but no endpoint can open the dashboard: the home page, the
  inbound screens, the suite summary, the partner sections and the reception references no longer need
  an API to exist.

## [0.32.0] - 2026-11-29

### Added
- Inbound deferred outcomes: with `outcomes` on a source, its receptions dispatch switchyard-contracts'
  `DeferredOutcome` events (contracts ^1.3), which Signalbox attaches to its sends. The send's reference
  is read from the file name (a regular expression) or the body (`json:` path). Without a reader, the
  whole reception is one outcome with `status`. A reader
  (`Tollbooth\Inbound\Outcome\OutcomeReaderInterface`, given an `OutcomeDraft`) reads one outcome per
  line of an ack file. A source may carry outcomes only, without a handler or a workflow. The number of
  outcomes published is kept in the reception's metadata. See `docs/inbound.md`.

### Fixed
- Inbound: metadata added to a reception while it is handled is now saved.
- Inbound: a CSV preview keeps ragged lines (a reason only on refused ones) in their columns.

## [0.31.0] - 2026-11-29

### Added
- An "Inbound" section on the Switchyard suite's partner page (switchyard-kit 1.3 and
  switchyard-contracts 1.2): for each partner key, its sources with their channel, what arrived in the
  last 24 h, the last reception, what is left to replay, and each source's problems, linking to the
  inbound screens. A source's `partner` key is the one the other products use.

## [0.30.0] - 2026-11-29

The inbound module: what partners send outside your APIs. It is off by default; nothing changes for an
application that does not enable it. Read `docs/inbound.md`.

### Added
- An optional **inbound** module (`tollbooth.inbound`, off by default) for what partners send outside
  your APIs. Each source is declared in configuration; each item it receives becomes a *reception*
  with its raw content kept in a Flysystem storage (a local folder by default) and its state:
  received, handled, failed, quarantined, duplicate or rejected.
- Webhook sources: one route per source (`path`), outside the API groups. The request is checked by
  an HMAC signature (`plain` with an optional prefix such as `sha256=`, or `timestamped` like Stripe's
  `t=…,v1=…` with a tolerance), by a host `InboundVerifierInterface`, and by an optional IP allow list.
  Refused requests are kept as `rejected` receptions without their body and answer 401 or 403; bodies
  over `max_body_size` answer 413. A delivery already received (same `event_id`, read from a JSON path
  or a header, or same content) answers 200 and is not handled again; a new one answers 202.
- Receptions are handled by the source's `handler`, a service implementing `InboundHandlerInterface`,
  on Messenger when the host routes `Tollbooth\Inbound\Messenger\HandleReception` to a transport, right
  away otherwise. Throwing `UnreadableReception` quarantines the reception; any other exception marks it
  failed. Every attempt is recorded.
- Files sources (`channel: files`): Tollbooth reads a partner's files from any Flysystem storage you
  declare (an SFTP server, an S3 bucket, a local folder), in `path`, matching `pattern`. A file changed
  less than `stable_for` ago is still being written and waits for the next poll. Each file is streamed
  into the inbound storage, never loaded in memory, then moved (`after: { move_to: /archive }`),
  deleted, or left in place, where it is known by its path, size and date and read again only when it
  changes. The same content sent again under another name is a duplicate. One poll at a time per source
  (Symfony Lock).
- Mailbox sources (`channel: mailbox`): Tollbooth reads an IMAP folder (`mailbox: { dsn:
  'imaps://user:password@host:993', folder: INBOX }`) with its own small IMAP client, so no PHP
  extension and no extra library. Mails can be filtered on the sender (`from: ['*@supplier.example']`,
  a weak check since senders can be forged) and the subject (`subject: '/price list/i'`). With
  `attachments: '*.csv'` each matching attachment becomes a reception, so the handler gets the CSV
  itself; without it each whole mail does (`message/rfc822`). Mails are then moved to a folder (created
  when missing; copy and delete on servers without MOVE), flagged as seen (`after: flag`, then only
  unseen mails are read), deleted, or left and known by their `Message-ID`. `MailMessage::parse()` gives
  handlers the headers, text and attachments of a kept mail.
- `tollbooth:inbound:poll [source] [--limit=100]` reads the polled sources and records each poll
  (found, received, error) for the health checks. With switchyard-contracts installed, each polled
  source is a recurring task on its own `poll_every` (5 minutes by default), and the nightly prune too,
  so Headway runs them and shows their history.
- A source can start a Fluxx workflow instead of a handler (`workflow: carrier_orders_import`), through the
  switchyard-contracts schedulable targets: the run's cause is the reception (`tollbooth:reception:<id>`)
  and its `reception` parameter the id, which the workflow reads with the public `Receptions` service
  (`get()` and `content()`). The reception records the run it started. Fluxx is never required: without
  it, only handlers are available.
- Expectations per source: `expect: { every: 6 hours }`, or `expect: { schedule: '0 8 * * 1-5', grace: 30 minutes,
  timezone: Europe/Paris }` for a file due by 8:00 on weekdays (needs `dragonmantank/cron-expression`), and
  `credentials_expire_at` for the access a partner gave us. Each source gets a health check, `inbound.<source>`:
  missed expectation, failed or stale polls, expiring access, a burst of refused deliveries, receptions to
  replay. Through switchyard-kit they show on the suite's health page, where Flagman can alert on them.
- Inbound screens in the dashboard (`Inbound` in the menu, with the count of sources that need a look):
  the sources, worst first, with their health, last reception and last day; a source's page with its
  configuration (no secret), its recent receptions and **Poll now**; the reception log filtered by
  source and state; a reception's page with its metadata, verification, attempts, what it started
  (the Fluxx runs, through the suite's resolvers), its headers, a preview of its content (JSON indented,
  CSV as a table) and its download, and **Replay**, confirmed in the suite's dialog, with a strong
  confirmation for a reception already handled. Contents, replay and polls need the operator level.
  Every text is translated (en, fr), health findings included.
- `tollbooth:reception:<id>` references resolve to the reception's page, so a Fluxx run a webhook, file or
  mail started links back to it.
- Flagman signals: `tollbooth.inbound.failed` and `tollbooth.inbound.quarantined`, one event per
  reception, with its source, partner and channel as attributes.
- Commands: `tollbooth:inbound:setup` creates the tables (`--dump-sql` for a migration),
  `tollbooth:inbound:replay <id>` handles a failed, quarantined or handled reception again from its kept
  original, `tollbooth:inbound:prune` deletes contents and receptions past their retention
  (`retention: { content: 30 days, receptions: 90 days }`, overridable per source).
- Requires `doctrine/dbal` and `league/flysystem` when the module is enabled (both suggested).

## [0.29.1] - 2026-11-28

### Fixed
- The dashboard draws what nears or hits a limit, deprecations, warnings and 429s in the suite's status
  amber (`--sy-amber`, switchyard-ui 1.2), so they stay amber whatever colours the user picks; with an
  older switchyard-ui they keep the accent as before.

## [0.29.0] - 2026-11-28

### Changed
- Requires switchyard-kit 1.0 and switchyard-ui 1.0, the suite's first stable versions, and
  sevj/switchyard-contracts 1.0 when it is installed. The PHP constraint reads `^8.4` instead of `>=8.4`.

### Upgrade notes
- A host that pins switchyard-kit or switchyard-ui to 0.x moves them to `^1.0` with Tollbooth. Nothing else
  changes for the host.

## [0.28.0] - 2026-11-28

### Added
- With sevj/switchyard-contracts (`^0.2`, now suggested) installed and monitoring on, an API call is linked
  with the Fluxx workflows it starts. While an endpoint serves the main request, Tollbooth answers
  `tollbooth:call:<id>` as the current cause (tag `switchyard.cause_provider`), which Fluxx records on the
  runs the handler starts. Tollbooth also resolves `tollbooth:call:<id>` into a link to the call on the
  requests screen, labelled with its method, path and consumer (tag `switchyard.reference_resolver`), so
  Fluxx's "Started by" opens the call. Nothing to configure.
- The call detail on the requests screen gains a *Started* section listing what the other Switchyard
  products started because of the call (every `switchyard.caused_objects_provider`), each linked through
  the installed reference resolvers. It is hidden when the call started nothing.
- `CallReaderInterface::find(string $id)` loads one recorded call by id, or null once it is pruned.
- `?call=<id>` on the requests screen opens that call even when the filters or the page do not include it.

### Changed
- A call gets its id when its request starts instead of when it is recorded, and keeps it in the
  `_tollbooth_call_id` request attribute. Ids keep their format and still sort by time, now the time the
  call started. The live tail follows the time calls were recorded, so a slow call that finishes after a
  quicker one started later is not missed.

### Upgrade notes
- `Tollbooth\Monitoring\CallReaderInterface` has a new method, `find(string $id): ?CallRecord`. A host that
  implements the interface itself must add it; hosts that only use Tollbooth's Doctrine storage have
  nothing to do.

## [0.27.0] - 2026-11-28

### Added
- `tollbooth.dashboard.access: roles` lets the Switchyard suite's roles decide what each user reaches in
  the dashboard: `ROLE_TOLLBOOTH_VIEWER` reads every screen, `ROLE_TOLLBOOTH_OPERATOR` also issues,
  rotates, re-plans and revokes API keys, and `ROLE_SWITCHYARD_ADMIN` also edits the rate limit plans.
  Buttons a user may not use are hidden and their routes answer 403. The default, `open`, keeps today's
  behaviour: whoever the firewall lets in can do everything. `roles` needs symfony/security-bundle; the
  roles come from switchyard-kit's user management or from the host's role hierarchy.
- Tollbooth's card on the Switchyard suite's home page (`/switchyard`) shows today's requests and error
  rate (or the number of endpoints when monitoring is off) and the active API keys, then up to three lines:
  breaking changes since the last contract snapshot, endpoints failing today above
  `tollbooth.health.error_rate`, and keys expiring within `tollbooth.health.key_expiry_days`. Each one
  links to its dashboard screen. With `tollbooth.dashboard.access: roles`, users without a Tollbooth role
  get an empty card.
- The suite's activity feed lists what Tollbooth keeps a date for: API keys issued and expired, and contract
  snapshots recorded with their number of breaking changes. Rotating or revoking a key leaves no record
  yet, so neither appears there, and no actor is shown because Tollbooth does not store who did what.
- The suite search (`Ctrl+K`) finds Tollbooth's endpoints by path, method and path, name or operation id;
  models by name; API keys by name or public id (never by secret); and the other consumers seen in the
  last 24 hours. Each result opens its dashboard screen, and users without a Tollbooth role get none.
- On the suite's health page, Tollbooth's checks have readable labels ("Rate limit storage", "Stockage des
  limites") and their details in the dashboard's language; their ids (`metadata`, `rate_limit_storage`,
  ...) do not change. `CheckResult::ok()`, `warning()` and `critical()` take an optional translation key
  and parameters so that a host's own checks can do the same (see docs/health.md). The health report and
  its JSON keep their English summaries.

### Changed
- Requires the released switchyard-kit (`^0.3`) and switchyard-ui (`^0.1.8`) instead of their development
  branches. The stat band figures now come from switchyard-ui.
- The dashboard is drawn with [switchyard-ui](https://github.com/sevj/switchyard-ui), the shared look of the
  Switchyard suite: its tokens, stylesheet, fonts, script, asset route and Twig helpers moved there, and the
  dashboard's own stylesheet and script keep only what Tollbooth alone draws. The screens look the same;
  this was checked screen by screen against screenshots in both themes.
- The search box of a list is focused with `/`. `Ctrl+K` still focuses it while no suite-wide search is
  installed.
- The theme choice is kept under `switchyard.theme` and shared with the other Switchyard back offices. A
  choice saved under `tollbooth.theme` is still read.
- Dashboard assets are served at `<path>/assets/{package}/{file}` (`ui` or `tollbooth`) instead of
  `<path>/assets/{file}`.
- PHP 8.4 is required again, the floor of the Switchyard suite; switchyard-ui needs it.
- The dashboard pages extend the shell of [switchyard-kit](https://github.com/sevj/switchyard-kit), the
  Switchyard suite's shared back office: Tollbooth declares itself as a product and its menu through the
  kit's providers. Alone, the dashboard looks the same, checked again against screenshots in both themes.
  With another Switchyard product installed, a suite bar with a product launcher appears above the pages
  and the theme switch moves to its user menu. Twig and the Translation component, which the kit requires,
  are now installed with Tollbooth.
- The dashboard moves to the Switchyard suite's URLs: `/switchyard/tollbooth/{group}/{screen}` instead of
  `/_tollbooth/{screen}/{group}` (the API group comes first), and the health screen is `{group}/health`
  instead of `status/{group}`. The old addresses, under `/_tollbooth` or under a custom
  `tollbooth.dashboard.path`, answer with a permanent redirect, query string included. The route names
  (`tollbooth_dashboard_*`), the documentation and the health probes keep their paths.

### Fixed
- The documentation page was always dark: it now follows the theme chosen in the Switchyard back offices
  (light, dark, or the system's setting).

### Upgrade notes
- Protect `/switchyard` with the application firewall and an access rule, as `/_tollbooth` was:
  `- { path: ^/(switchyard|_tollbooth), roles: ROLE_ADMIN }`. To keep the old address, set
  `tollbooth.dashboard.path: /_tollbooth`.
- Register `Switchyard\Ui\SwitchyardUiBundle` and then `Switchyard\Kit\SwitchyardKitBundle` in
  `config/bundles.php` if Symfony Flex did not. Without them the dashboard turns itself off, like when Twig
  is missing.
- Move to PHP 8.4 if the application still runs PHP 8.3.

## [0.26.1] - 2026-11-28

### Fixed
- The package now requires every Symfony component it uses directly: Config, Console, DependencyInjection,
  Filesystem, HttpFoundation, HttpKernel and Routing, at `^7.4 || ^8.0`. They used to come only through
  FrameworkBundle, which lets Composer pick Console 6.4, and on Console 6.4 the container failed to
  compile because Tollbooth's console commands need Console 7.3 or later. Applications with recent
  Symfony versions see no change.
- The test suite passes with the lowest allowed dependencies (Symfony 7.4): the test kernel gives PHPUnit
  its exception handler back when it shuts down, PHPUnit ignores deprecations raised only inside vendor
  code, and PHPStan accepts `symfony/type-info` 8.2, where `Type` became generic.

## [0.26.0] - 2026-11-28

### Changed
- The Composer package is now `sevj/tollbooth`, matching its repository. It replaces
  `tollbooth/tollbooth-bundle`, so applications that require the old name keep resolving; change the
  `require` line to `sevj/tollbooth` when convenient.
- PHP 8.3 is supported: the minimum goes from 8.4 to 8.3, the floor shared by the Switchyard suite.
  Symfony 8 still needs PHP 8.4; on PHP 8.3 Composer installs Symfony 7.4. The whole test suite passes
  on PHP 8.3 with Symfony 7.4, PHPUnit 12 and DoctrineBundle 2.
- The development requirements accept PHPUnit 12 and DoctrineBundle 2 so the suite can run on PHP 8.3.

## [0.25.1] - 2026-11-25

### Fixed
- Long model names are shown whole on the models screen: diagram cards widen to their longest name or
  field (up to 480 pixels) instead of cutting them, and the list widens up to 300 pixels, then ends the
  name with an ellipsis and shows it whole on hover, keeping the count inside the panel.
- The dashboard and health pages read the database far less: the map in live mode went from about 100
  queries to about 20, the consumers screen from 65 to about 20, the health report from 45 to about 25.
  The aggregation state is read once per request, the active consumers curve and the consumers' last calls
  and minute peaks are read in one query each instead of one per bucket or per consumer, and the health
  checks of the key and plan tables compare the schema at most every 5 minutes.

## [0.25.0] - 2026-11-25

### Added
- The consumers screens and API key management work without monitoring: the keys are listed without their
  traffic.
- Application normalizers tagged `serializer.normalizer` without a `serializer` attribute also serve
  Tollbooth's serializers, so they apply to endpoint responses and request bodies without extra tagging.
- The exposure finding also reports a Tollbooth page that a firewall covers but no `access_control` rule
  protects with a role.

### Fixed
- An endpoint whose return type is nullable is documented with its success response and a 204; it used to
  be documented as a 204 only.
- An empty answer with a declared status other than 200 carries the group's content type instead of
  `text/html`.
- The tokens of the dashboard forms are tied to the session when there is one.
- The health report route is built from `health.probe_path` (`<probe_path>.json`) instead of `docs.path`;
  the default URL, `/_tollbooth/health.json`, is unchanged.

### Upgrade notes
- With a custom `docs.path` or `health.probe_path`, the health report moves to `<health.probe_path>.json`.

## [0.24.0] - 2026-11-25

### Security
- A key presented with the wrong prefix (`tb_live_` for a test key, or the reverse) is refused. Keys declared
  in configuration take a `test: true` setting for `tb_test_` keys; `tollbooth:api-key:generate --test`
  prints it.
- Stored API keys are looked up again on each request: in a long-running worker (FrankenPHP, RoadRunner),
  a key revoked by another process used to stay valid until the worker restarted.
- An endpoint that requires scopes and also accepts anonymous calls no longer lets those calls through:
  they answer 401 with the challenges of the other accepted methods. Before, `[api_key, anonymous]` with
  a scope refused a key without the scope but accepted a call without any key.

### Fixed
- After the sunset, `gone_after_sunset` answers 410 once the caller is authenticated, so monitoring records
  the remaining calls under their consumer instead of the client IP; it no longer applies when the Changes
  module is disabled.
- Monitoring records the file size of a `BinaryFileResponse` instead of 0, logs a failed aggregation under
  its own message, and two servers aggregating the same minutes no longer log an error.
- The unused endpoint finding looks back no further than `monitoring.aggregates_retention_days`, so it no
  longer names endpoints whose calls were purged.
- With `tollbooth.rate_limit.enabled: false`, the OpenAPI documents and the dashboard pipeline no longer
  describe group and endpoint limits that nothing counts; with rate limiting on but no plan, the pipeline
  shows the endpoint's own limits.
- Rate limit counters are updated under a local file lock when the application configures no
  `lock.factory`: concurrent calls could be under-counted.
- Dashboard screens of a disabled module (requests, consumers and keys without monitoring, models without
  docs, changes, health) have no route any more: their URL answered 500 instead of 404.
- The dashboard's forms compare only the host of the browser's `Origin`: behind a proxy that terminates TLS,
  every form used to be refused unless trusted proxies were configured.
- `tollbooth:diff` stops with exit code 2 on an unknown `--fail-on` or `--format` value: a misspelled
  `--fail-on` used to make the check pass in CI. When the monitoring database cannot be read, it lists the
  changes without their impact instead of failing.
- Mistakes that used to surface only at run time stop the build with a message naming the cause: an empty
  list of authentication methods, an endpoint whose route name is one of Tollbooth's own pages (it used to
  be replaced silently), the same named limit in two `#[RateLimit]` attributes (the last one used to win),
  a `#[Query]` argument of an unsupported type and a `#[Body]` argument that is not a class. Enabling the
  dashboard explicitly without Twig or the Translation component also stops the build with a message.
- `#[IsGranted]` and `denyAccessUnlessGranted()` on an endpoint answer 403 instead of 500, a Symfony
  `AuthenticationException` thrown by a handler answers 401, and a bare `ValidationFailedException` answers
  422 with its violations.
- An endpoint that accepts only `user` challenges with `WWW-Authenticate: Session` instead of `Bearer`.
- A key provider of your own (`auth.api_key_provider`) that implements `ManageableApiKeyProviderInterface`
  is now used by the dashboard and `tollbooth:api-key:generate --store` to manage keys. Combining
  `api_key_provider` with `doctrine_keys` stops the build, since the table would never be read.
- An `expires_at` that is not a date stops the build, instead of making every call with an API key fail.
- `tollbooth:api-key:generate --store` refuses a name already taken and `--plan` refuses a plan that does
  not exist, instead of failing on a database error or saving an unknown plan.

### Upgrade notes
- Add `test: true` to the keys of `tollbooth.auth.api_keys` that start with `tb_test_`: without it, they are
  refused.
- Endpoints that require scopes and accept `anonymous` now refuse anonymous calls (401). Drop the scope
  or `anonymous` from those endpoints if open access was intended.
- The build now stops on mistakes it used to accept (empty `auth` lists, duplicate limit names, endpoint
  route names taken by Tollbooth's pages, `#[Query]` or `#[Body]` arguments of an unsupported type,
  `api_key_provider` together with `doctrine_keys`, an `expires_at` that is not a date): fix what the
  message names.

## [0.23.1] - 2026-11-25

### Added
- A `docs/` folder documents every part of the bundle in detail: getting started, one reference page
  per module (endpoints, HTTP contract, configuration, authentication, rate limiting, monitoring,
  health, OpenAPI, contract changes, dashboard), guides (migrating Symfony controllers, deprecating an
  API version, several servers, extending) and a page for coding agents. The README points to it and
  explains how to install the bundle from its GitHub repository.

## [0.23.0] - 2026-11-25

### Added
- Successful `GET` answers of endpoints carry an `ETag` computed from their body, and answer
  `304 Not Modified` without a body when the request's `If-None-Match` matches it. The OpenAPI document
  lists the header and the 304. `tollbooth.output.etag: false` turns it off.
- An endpoint whose `__invoke()` returns a Symfony `Response` is documented as such: a file or a stream
  (`BinaryFileResponse`, `StreamedResponse`) as an `application/octet-stream` binary body, a
  `JsonResponse` as a free-form JSON body, any other response without a body schema. These classes no
  longer appear as models.

### Fixed
- A call that a Symfony firewall authenticates from an `Authorization: Bearer` header (a personal token
  read by a custom authenticator, for instance) is accepted by endpoints that allow the `user` method.
  It used to be taken for a JWT and refused with 401 unless the endpoint also allowed `jwt`.

## [0.22.0] - 2026-11-25

### Added
- A light theme for the dashboard. The dashboard follows the system setting until a choice is made at
  the bottom of the menu (auto, light or dark), which the browser remembers. Every colour of the pages,
  charts and diagrams now comes from the theme; an exported model diagram keeps the dark colours.

## [0.21.1] - 2026-11-25

### Fixed
- The changes screen lays its rows out again: the endpoints screen of 0.21.0 gave its own grid to a CSS
  class the changes screen already used for element names.

## [0.21.0] - 2026-11-25

### Added
- An endpoints screen in the dashboard (`/_tollbooth/endpoints/{group}`), opened from the "Endpoints"
  menu entry that used to lead to the map: every endpoint of the group with its resource and
  authentication and, with monitoring, its calls, error rate, p95 and 429s over the chosen range. The
  list sorts on each column and filters the failing, slow, throttled, deprecated and uncalled endpoints.

## [0.20.1] - 2026-11-25

### Fixed
- On the dashboard map, a link that goes around blocks no longer enters a block at the same height as
  the link to its neighbour, and link labels are drawn over the lines they cross.
- A long subtitle no longer pushes the buttons of a dashboard screen under its title: the subtitle wraps
  instead.

## [0.20.0] - 2026-11-25

### Changed
- With `tollbooth.rate_limit.doctrine_plans` on, the table now holds every plan: all of them, the ones
  that came from the configuration included, are edited and deleted from the dashboard, which also
  chooses the default plan and the plan of anonymous calls. Nothing needs to be declared in YAML any
  more. `plans`, `default_plan` and `anonymous_plan`, when present, fill the table the first time
  `tollbooth:plan:setup` finds it empty, and apply while the table cannot be read.
- `tollbooth:plan:setup --import` copies the declared plans the table lacks.
- A plan cannot be deleted while it is the default or anonymous plan. The health check of the table
  warns when it holds no plan, since calls are then not limited.

### Upgrade notes
- If you enabled `doctrine_plans` with 0.19.0, run `bin/console tollbooth:plan:setup --import`: it adds
  the columns marking the default and anonymous plans and copies your declared plans into the table,
  which from then on is the only one read.

## [0.19.0] - 2026-11-25

### Added
- Rate limit plans can be stored in a database table (`tollbooth.rate_limit.doctrine_plans`), next to the
  plans declared in the configuration, which keep working and stay read-only. `tollbooth:plan:setup`
  creates the table (or prints its SQL with `--dump-sql`). A stored plan applies from the next call: the
  list is cached for a minute in the rate limit `cache_pool` and the cache is cleared on every change.
- A configuration screen in the dashboard (`/_tollbooth/configuration/{group}`) lists the plans with
  their limits, the number of keys on each and where they come from, and creates, edits and deletes the
  stored ones with signed forms; a plan still used by a key cannot be deleted. It also shows the current
  value of every `tollbooth.*` setting by section, with the health token hidden. The consumers screen
  links to it.
- A health check turns critical when the table of plans cannot be read; only the declared plans apply
  meanwhile.

### Upgrade notes
- To edit plans from the dashboard, enable `tollbooth.rate_limit.doctrine_plans` and run
  `bin/console tollbooth:plan:setup`. Rate limiting is now active when this option is on, even with no
  plan declared under `plans`.

## [0.18.0] - 2026-11-25

### Changed
- The models screen explains itself: a sentence says what a model is, the list of models labels its
  count as the number of endpoints using each one, the diagram legend explains the `N×` badge (reused
  in N models) and the cards say "output" or "input" in the dashboard's language.
- The JSON preview of a model says it is only a preview, marks the envelope and field case of your
  configuration with a dot, and links back to them after you try another format.

## [0.17.1] - 2026-11-25

### Fixed
- Consumer names in the dashboard now open the consumer's page wherever they appear: top consumers
  of an endpoint, the "Needs attention" list of the map, the impact of a change, the flow diagram of
  the consumers screen and the detail of a request (which keeps a link to filter its calls).

### Added
- The impact of a change, in `tollbooth:diff --format=json`, lists the ids of the consumers
  next to their names (`consumer_ids`).

## [0.17.0] - 2026-11-25

### Changed
- The dashboard map shows every path whole: blocks widen to the longest path, and the map switches
  between three and two columns to fit the screen instead of cutting paths short.
- Each endpoint row of the map has fixed, labelled columns: calls, error rate and p95 with live
  traffic, success status and authentication in structure mode. The error rate no longer takes the
  place of the call count, and deprecation and throttling show as tags next to the path.
- The endpoint page splits its panels into two tabs: *Definition* (declaration, request, responses,
  examples) and *Statistics* (latency, status codes, consumers, recent errors). The tab is kept in the
  address (`#stats`), and the map opens the statistics tab when it shows live traffic.
- Each step of the endpoint pipeline now says what its footer means: the status it refuses or answers
  with, and the share of calls that ended at that step, explained under the steps.

## [0.16.0] - 2026-11-25

### Added
- API keys can be stored in a database table (`tollbooth.auth.doctrine_keys`), next to the keys declared
  in the configuration, which keep working and stay read-only. `tollbooth:api-key:setup` creates the
  table (or prints its SQL with `--dump-sql`), and `tollbooth:api-key:generate --store` saves a new key
  in it.
- API key management in the dashboard: "New API key" on the consumers screen creates a key with its
  plan, scopes, expiry, allowed addresses and live or test prefix and shows it once; a consumer's page
  rotates its key (same id, new secret), changes its plan or revokes it. The forms carry a token signed
  with `kernel.secret` and are refused when the browser reports another origin.
- `ManageableApiKeyProviderInterface`, for providers that can save and remove keys, and the optional
  `createdAt` and `test` properties of `ApiKey`.
- A health check turns critical when the table of API keys cannot be read.

### Upgrade notes
- To manage keys from the dashboard, enable `tollbooth.auth.doctrine_keys` and run
  `bin/console tollbooth:api-key:setup`. Until the table exists, calls with a key not declared in the
  configuration fail.

## [0.15.1] - 2026-11-25

### Fixed
- Dashboard pages took 0.6 to 1.3 seconds: every page rebuilt the OpenAPI document of its group, sometimes
  twice, and checked the monitoring tables for the navigation. The OpenAPI documents are now built once
  per request and kept in the `cache.system` pool outside debug mode, the navigation keeps the model
  count and the collector state in `cache.app`, and the map draws its sparklines from one query. Pages
  now answer in 0.2 to 0.45 seconds on the demo. The documentation routes are faster for the same reason.

## [0.15.0] - 2026-11-25

### Added
- Changes screen in the dashboard (`/_tollbooth/changes/{group}`): the group's contract compared between
  the latest snapshot and the code, or between any two snapshots, with the count of each kind of change,
  the next version, each change with the calls and consumers it touches, the matching
  `tollbooth:diff` command for CI, a Markdown changelog for consumers to copy, and the releases with
  their breaking changes. The navigation shows how many breaking changes are waiting.
- Health screen in the dashboard (`/_tollbooth/status/{group}`): the overall status, every check grouped
  by source with its summary and duration, the findings, the facts and the probes with what they answer
  without a token.

## [0.14.0] - 2026-11-25

### Added
- Consumers screen in the dashboard (`/_tollbooth/consumers/{group}`): the rate limit plans with their
  limits and how many keys use them, a flow from consumers to the resources they call over 24 hours, and
  a table of consumers (every API key, plus users and JWT clients seen in the traffic, and anonymous
  callers grouped together) with plan, calls, daily quota used, peak per minute against the minute
  limit, 429s, error rate and last call. It filters on consumers near their limit, throttled or idle.
- Consumer page (`/_tollbooth/consumers/{group}/{consumer}`): calls since midnight against the daily
  quota with the time it runs out at the current pace, calls per minute over the last hour against the
  minute limit, endpoints used, the breaking and risky changes since the last contract snapshot and the
  deprecated endpoints it still calls, and its key: id, expiry, allowed IPs, scopes and last call.

## [0.13.0] - 2026-11-25

### Added
- Requests screen in the dashboard (`/_tollbooth/requests/{group}`): the recorded calls, newest first,
  filtered by endpoint, status class or exact status, consumer, minimum duration and period, with a live
  tail that adds new calls every two seconds and an NDJSON export. Opening a call shows its consumer and
  client, the pipeline steps it went through and the one that answered, the state of each rate limiter
  at that moment, and the response headers and problem body rebuilt from what was recorded.
- Monitoring records the state of each rate limiter with every call, read from the `RateLimit-Policy`
  and `RateLimit` headers of the response (`CallRecord::$limiters`).
- `CallQuery` accepts an exact `status`, a `minDuration` in milliseconds, an `after` cursor and an `id`.

### Upgrade notes
- The monitoring table of calls gains a `limiters` column. Run `bin/console tollbooth:monitoring:setup`,
  or `ALTER TABLE tollbooth_call ADD limiters TEXT DEFAULT NULL` (with your table prefix). Calls recorded
  before have no limiter state.

## [0.12.0] - 2026-11-25

### Added
- Models screen in the dashboard (`/_tollbooth/models/{group}/{model}`). It lists the group's output
  models, input models and enums, draws the selected model with the models it refers to (one level, two
  levels or all), shows its fields with their rules as a table, the endpoints that return or accept it,
  and a preview of how it is serialized in each envelope and field name case. The diagram downloads as
  SVG. The endpoint page links its body and response models to this screen.

### Changed
- Enum schemas in the OpenAPI documents carry the name of their PHP enum as `title`. Contract diffs
  ignore it.

## [0.11.0] - 2026-11-25

### Added
- Endpoint page in the dashboard (`/_tollbooth/endpoints/{group}/{name}`), opened from any row of the map.
  It shows the request pipeline with the endpoint's own settings (authentication and scopes, limits, body
  model, constraints, handler, response model and conventions) and, with monitoring, the share of calls
  each step answers and where the time goes around the p95. Below: the declaration as written in the
  source file, the request fields with their rules, the documented responses, example calls in cURL, PHP
  and JavaScript with an example response, the p50 and p95 latency over time, status codes, top
  consumers and recent errors grouped by message.
- `CallBreakdownInterface`, implemented by the Doctrine storage: calls by status code and errors grouped
  by status and message, with how many consumers met them and when they were last seen.

## [0.10.0] - 2026-11-25

### Added
- Operator dashboard under `/_tollbooth`, with its first screen: the API map of each group
  (`/_tollbooth/map/{group}`). It draws the group's endpoints by resource, links resources whose models
  embed or reference each other, and, with monitoring enabled, overlays the traffic of the last hour, day,
  week or month: requests, error rate, p95 latency, throttled calls and active consumers with their trend,
  each endpoint's share of calls and latency, and a "Needs attention" list of deprecated endpoints still
  called, failing, throttled and slower endpoints. The map exports to Mermaid. The pages are rendered with
  Twig, in English or French, and ship their own stylesheet, script and fonts.
- `tollbooth.dashboard.enabled`, `tollbooth.dashboard.path` and `tollbooth.dashboard.locale`.
- The health report warns when the dashboard is reachable outside any firewall.

### Upgrade notes
- The dashboard turns itself on when the application has `symfony/twig-bundle` and `symfony/translation`.
  Put `/_tollbooth` behind your firewall (an `access_control` rule such as
  `{ path: ^/_tollbooth, roles: ROLE_ADMIN }`), or set `tollbooth.dashboard.enabled: false`.

## [0.9.3] - 2026-11-25

### Fixed
- Names of groups, API keys and rate limit plans lost their dashes: Symfony's configuration turned
  `legacy-ios` into `legacy_ios`, so the consumer, its monitoring rows and its findings carried another
  name than the one configured. Names are now kept as written.

### Upgrade notes
- A consumer whose key name contains a dash shows under its real name from now on; monitoring rows
  recorded before keep the underscored one.

## [0.9.2] - 2026-11-25

### Fixed
- Lists of objects in a `#[Body]` (`@param list<OrderItemInput> $items`) were left as arrays of arrays
  unless the application happened to install `phpdocumentor/type-resolver`, because FrameworkBundle only
  reads docblock types with it. Tollbooth now requires it, so nested lists are hydrated and validated.
  Found while building the demo application.

## [0.9.1] - 2026-11-25

### Fixed
- `scopes: auto` on a group matched by `path` derived every scope from that path: `/backoffice/tickets`
  required `backoffice:write`. The group's path is now skipped, so it requires `tickets:write`.

### Upgrade notes
- Keys and tokens of a path-matched group with `scopes: auto` need the resource scopes instead of the
  group one.

## [0.9.0] - 2026-11-25

### Added
- `#[DeprecatedEndpoint(since:, sunset:, link:)]` adds `Deprecation`, `Sunset` and `Link` headers to every
  response of the endpoint and marks its OpenAPI operation `deprecated`. With
  `tollbooth.changes.gone_after_sunset`, a retired endpoint answers 410.
- `tollbooth:contract:snapshot <version>` saves the OpenAPI documents of every group under
  `tollbooth.changes.directory`, to be committed with the release.
- `tollbooth:diff [base]` compares the code (or `--target`) with a snapshot and classifies every change as
  breaking, risky, added, changed or deprecated, taking its direction into account. It reports the impact
  on monitored traffic, suggests the next version, prints a consumer changelog with `--format=markdown`,
  and fails CI with `--fail-on=breaking|risky`.
- Health finding: deprecated endpoints still called in the last 7 days, and by whom.

## [0.8.0] - 2026-11-25

### Added
- Health probes: `/_tollbooth/health/live` answers as long as PHP does, `/_tollbooth/health/ready` gives
  the overall status and fails with 503 on a critical check. Its details need the `tollbooth.health.token`.
- A full report at `/_tollbooth/health.json` and from `tollbooth:health`: checks, findings and facts
  (versions, environment, conventions, storages).
- Tollbooth checks the compiled metadata, the rate limit counter storage, and the monitoring tables with
  how far behind aggregation and purge are.
- Applications add checks by implementing `HealthCheckInterface` and findings with
  `FindingProviderInterface`; autoconfigured services are picked up. A failing check is critical and
  reported with its exception class only.
- Findings: endpoints above `error_rate` in the last hour, endpoints without a call in `unused_days`, API
  keys expired or expiring within `key_expiry_days`, and Tollbooth pages left outside any firewall.
- `ListableApiKeyProviderInterface` lets a key provider list its keys; the in-memory one does.

### Upgrade notes
- The probes are public routes. Leave `/live` and `/ready` reachable by the orchestrator, keep
  `/_tollbooth/health.json` behind the firewall, and set `tollbooth.health.token` from an environment
  variable.

## [0.7.0] - 2026-11-25

### Added
- `tollbooth.monitoring` records every call to an endpoint after the response is sent: endpoint, group,
  method, path, status, duration, consumer, IP, size, a short error description and the time spent in
  each step (`auth`, `rate_limit`, `hydrate`, `handler`, `serialize`). Bodies, headers and query strings
  are never stored, and server errors keep their exception class only.
- Calls are stored through Doctrine DBAL in the application's connection by default, or in a dedicated
  one. Each call is a single append-only insert. Finished minutes are aggregated in batch with a latency
  histogram; percentiles are estimated from it.
- `auto_maintenance` aggregates and purges at the end of requests, at most once a minute and once an hour,
  under a lock. `tollbooth:monitoring:maintain` does the same from a scheduler.
- `tollbooth:monitoring:setup` creates or updates the tables, or prints the SQL with `--dump-sql`.
- `CallReaderInterface` lists the latest calls with filters and a cursor, and gives per-minute series and
  totals per endpoint or per consumer.

### Changed
- A call refused for a missing scope (403) is now attributed to its consumer.

### Upgrade notes
- Monitoring is off until `tollbooth.monitoring.enabled: true`. It needs `doctrine/dbal`, usually through
  `doctrine/doctrine-bundle`, and `tollbooth:monitoring:setup` once.

## [0.6.0] - 2026-11-25

### Added
- One OpenAPI 3.1 document per group, generated from the compiled endpoint metadata and served at
  `/_tollbooth/openapi/{group}.json`, with a documentation page at `/_tollbooth/docs/{group}`.
- Schemas are read from PHP types, docblock types (`list<OrderView>`) and validation constraints, named
  in the group's case and wrapped in the group's envelope, JSON:API resource documents included.
- Each operation lists the errors it can actually answer (400, 401, 403, 404, 415, 422, 429) as problem
  details, its security requirements with their scopes, and its rate limit headers.
- `tollbooth:openapi:export [group] [--output=file] [--yaml]` prints or writes a document.
- `tollbooth.docs` sets the base `path`, the `title` and `version` of the documents, and whether the
  `ui` page is served. `tollbooth.docs.enabled: false` removes the routes.

### Upgrade notes
- The documentation routes are imported with the endpoints. Protect `/_tollbooth` with the firewall if
  the documentation must not be public.

## [0.5.0] - 2026-11-25

### Added
- Rate limiting per consumer. `tollbooth.rate_limit.plans` declares plans made of any number of limits
  (`["5/10 seconds", "60/minute", "1000/day"]`, or a map to name them). A consumer gets the plan of its
  API key or `default_plan`; anonymous consumers get `anonymous_plan`.
- Groups take `rate_limits`, shared by every call to the group, and endpoints take `#[RateLimit(...)]`,
  counted for that endpoint only. Both come on top of the plan.
- Windows are fixed and aligned on the clock (a day resets at 00:00 UTC), so clients get an exact reset
  time. A call refused by one limit is not counted against the others.
- Every response of a limited endpoint, errors included, carries `RateLimit-Policy` and `RateLimit`
  headers describing every limit. A refused call answers 429 with `Retry-After` and a `limiters` list in
  its problem details. `legacy_headers: true` adds `X-RateLimit-*` for the tightest limit.
- Counters live in any PSR-6 pool (`cache_pool`, `cache.app` by default), guarded by symfony/lock.
- Exceptions implementing `ProblemMembersInterface` add their own members to problem details.

### Upgrade notes
- Nothing is limited until plans or limits are declared. `tollbooth.rate_limit.enabled: false` removes
  the listeners altogether.
- With several servers, point `cache_pool` at a shared pool (Redis) and configure a shared lock store, or
  each server counts on its own.

## [0.4.0] - 2026-11-25

### Added
- Endpoints are authenticated, and every call gets a `Tollbooth\Auth\Consumer` (id, name, method, scopes,
  plan) that an endpoint can take as an argument. Four methods: `api_key`, checked by Tollbooth without
  any firewall; `jwt` and `user`, read from the token Symfony Security produced; `anonymous`, keyed on
  the client IP.
- Accepted methods come from `#[PublicEndpoint]`, then `#[Auth(...)]`, then the group's `auth`, then
  `tollbooth.auth.default`.
- Required scopes come from `#[Scope(...)]` (repeatable), then the group's `scopes`. `scopes: auto` on a
  group derives `<resource>:read` or `<resource>:write` from the first segment of the path and the HTTP
  method. Scopes apply to `api_key` and `jwt` consumers.
- A call without accepted credentials answers 401 with a `WWW-Authenticate` challenge per accepted method.
  An invalid, expired or IP-restricted API key answers 401 with the reason. A missing scope answers 403
  naming it.
- API keys (`tb_live_` or `tb_test_`, an id and a secret) are declared under `tollbooth.auth.api_keys`
  with their scopes, plan, expiry and allowed IPs. Only a SHA-256 hash of the secret is kept.
  `tollbooth:api-key:generate` creates one and prints its configuration. Keys can come from any service
  implementing `ApiKeyProviderInterface`.
- The container build fails when an endpoint accepts `jwt` or `user` and `symfony/security-bundle` is
  not installed.

### Upgrade notes
- Endpoints now require an API key by default. To keep them open as in 0.3, set
  `tollbooth.auth.default: [anonymous]`, or mark open endpoints with `#[PublicEndpoint]`.

## [0.3.0] - 2026-11-25

### Added
- `tollbooth.groups` declares sets of endpoints that form one API. An endpoint joins a group by namespace
  (`namespace: App\Api\Partner`), by path (`path: /admin`), or explicitly with
  `#[Endpoint(group: 'partner')]`; the explicit group wins, then the longest namespace, then the longest
  path. A group can mount its endpoints under a `prefix` and override `output.envelope` and `output.case`;
  what it leaves out comes from the top-level settings.
- Endpoint names only need to be unique inside their group. Routes of grouped endpoints are named
  `tollbooth_<group>_<name>`.
- When `path_prefix` is empty, errors under the prefix of any group answer problem details.

### Upgrade notes
- `default` is reserved as the name of the group of endpoints that match no other group.

## [0.2.0] - 2026-11-25

### Added
- `tollbooth.output.envelope` wraps every successful response: `plain` (as is, the default), `data`
  (`{"data": …}`) or `json_api`. With `json_api`, an object with an `id` becomes a resource object
  (`type`, `id`, `attributes`), a list of them a collection, anything else goes under `meta`, and the
  response is sent as `application/vnd.api+json`.
- `tollbooth.output.case` converts field names in request bodies, response bodies and validation errors:
  `preserve` (the default), `snake_case` or `camel_case`. Tollbooth serializes through its own named
  serializers, so the application's `serializer` service keeps its own configuration.
- `#[Body]` takes validation `groups`.
- A body of the wrong JSON type (`"quantity": "two"`) answers 422 with one violation per field, instead of
  a generic 400. A body that is not JSON answers 415.
- Any error under `tollbooth.path_prefix` answers problem details, including the router's 404 and 405 (with
  their `Allow` header). Router errors carry no `detail`, so internal URLs are not echoed back.

### Changed
- `#[Body]` no longer extends Symfony's `#[MapRequestPayload]`: Tollbooth reads the body itself, so that
  it follows `tollbooth.output.case`. Only JSON bodies are accepted.

### Upgrade notes
- `#[Body]` only takes `groups`. Remove any `#[MapRequestPayload]` option passed to it, such as
  `acceptFormat` or `validationFailedStatusCode`.

## [0.1.0] - 2026-11-25

### Added
- `#[Endpoint]` turns an invokable service into an API endpoint: HTTP method, path, success status and an
  optional name. The route is generated from it, and its metadata is read once when the container is built,
  never on a request.
- The `tollbooth` route loader imports every endpoint, under the optional `tollbooth.path_prefix`.
- Route parameters are bound to `__invoke()` arguments by name. An `int` or backed enum argument restricts
  its route parameter, so `/things/abc` answers 404 instead of reaching the endpoint.
- `#[Query]` reads one query parameter into a typed argument (`string`, `int`, `float`, `bool`, backed enum,
  `array`). A missing parameter falls back to the default value or `null`; a missing required parameter or
  a value of the wrong type answers 400.
- `#[Body]` deserializes the request body into an object and validates it, on top of Symfony's
  `#[MapRequestPayload]`.
- The value returned by an endpoint is serialized to JSON with the declared status. `null` answers
  `204 No Content` when the declared status is 200.
- Errors thrown by an endpoint answer RFC 9457 `application/problem+json`, with a `violations` list for
  validation failures. The message of a server error is only shown in debug mode.
