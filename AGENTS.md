# Tollbooth

Symfony bundle that turns attribute-declared endpoints into a complete API (routing, hydration and validation, output conventions, OpenAPI documentation, rate limiting, call monitoring, health checks, contract changes) and receives what partners send outside the APIs (webhooks, files, mails), with an operator dashboard. Part of the [Switchyard](https://github.com/sevj/switchyard) suite.

This file guides an agent that develops Tollbooth itself. To use Tollbooth in an application, read `README.md` and `docs/` (`docs/agents.md` is written for coding agents that integrate it).

Design: the README and `docs/` describe the bundle; `docs/design/tollbooth-inbound.md`, `inbound-pull.md` and `quotas.md` in the switchyard repository (`../switchyard`) cover the inbound module and quotas, with `docs/design/suite.md` for the suite's conventions, extension points and roles, and `docs/storage.md` for storage. Dashboard mockup (reference for every screen): https://claude.ai/artifact/G78sXfUVM7Rj5CMDDp5GQy. `ROADMAP.md` lists what is done, in progress and planned: update it in the branch that delivers a feature.

## Workflow

- Default branch: `master`. One feature or fix per branch, cut from it: `feature/<name>`, `fix/<name>`. Never commit on the default branch.
- A branch is merged with `git merge --no-ff` once the feature is complete and `composer qa` is green.
- Merging into the default branch, pushing it, tagging and releasing are asked to the user first. Feature branches can be pushed.
- Git over SSH only (`git@github.com:sevj/tollbooth.git`).
- `CHANGELOG.md` follows Keep a Changelog 1.1.0. The branch fills `[Unreleased]` as it goes, with *Upgrade notes* whenever the host application has something to do; entries are written for the host developer, in full sentences. The release commit turns `[Unreleased]` into the version with its date, then the version is tagged `vX.Y.Z`.
- Commit messages in English, imperative mood, one concern per commit.
- A change another Switchyard package needs (switchyard-kit, switchyard-ui, switchyard-contracts, another product) goes on a branch of that package, never on its default branch.
- A branch that needs an unreleased version of another Switchyard package declares it in `composer.json`, with that package's `vcs` repository (`"no-api": true`): `"sevj/switchyard-kit": "dev-feature/storage as 1.4.0"`, the version being the one it will be released as. `composer install` then works from a fresh clone; the release replaces it with the released constraint.
- Before calling a dashboard screen done, compare it with its board in the mockup, screen by screen, with screenshots.

## Running things

PHP is not installed on the host: everything runs in Docker. `vendor/` and the caches (test kernel, PHPStan, php-cs-fixer) live in Docker volumes, never on the Windows bind mount: it is slow (75 s instead of 3 s for `composer qa`), and it makes Symfony's glob discovery skip classes in kernel tests (false "Cannot autowire" failures). Containers are capped at 2 CPUs.

```
docker compose run --rm php composer install
docker compose run --rm php composer qa        # cs, stan, deptrac, test
docker compose run --rm php composer test      # PHPUnit only
docker compose run --rm php composer cs-fix
```

- Read the exit code of the command itself (`composer qa; echo $?`), never through a pipe.
- `TypedColumnsTest` also runs the conversion on PostgreSQL when `TOLLBOOTH_TEST_POSTGRES_URL` holds a connection URL.
- The Redis rate limit tests run when `TOLLBOOTH_TEST_REDIS_URL` holds a DSN: `docker compose up -d redis`, then `docker compose run --rm -e TOLLBOOTH_TEST_REDIS_URL=redis://redis:6379 php composer test`.
- `demo/` is a shop backend with six APIs on PostgreSQL, to try features by hand and develop the dashboard against real data (`demo/README.md`); it is excluded from the package. `demo:setup`, `demo:seed`, then `docker compose up -d demo` serves it on http://localhost:8080 and `demo:traffic` sends live calls. When a feature changes what an API can do, give the demo an endpoint that shows it. A bug the demo reveals is fixed on its own `fix/` branch with a regression test.
- To see a page, `scripts/browse.ts` drives headless Edge over CDP on this repository's own port (9473); run it with a `tsx` from another project, for instance `../lignee/node_modules/.bin/tsx`. It refuses to start if the port is taken. Never open a visible browser window.

## Architecture

- `TollboothBundle` extends `AbstractBundle`; configuration under `tollbooth:`.
- Modules under `src/`, one namespace each, boundaries enforced by `deptrac.yaml`:

  | Module | Role |
  | --- | --- |
  | `Core` | Endpoint attributes (auth and scope declarations included), groups, compiled metadata, routing, request hydration, responses, output conventions, problem details, the health contract, the storage base (`Core\Doctrine`) |
  | `Auth` | Consumers, API keys, reading the Symfony token for JWT and session users, access checks |
  | `Docs` | OpenAPI generation and the documentation UI |
  | `RateLimit` | Plans, window counters (cache pool and lock, or a Lua script on Redis), rate limit headers, 429 |
  | `Monitoring` | Call collection, storage adapters, aggregation |
  | `Health` | Runs the checks and findings, probes, report; each module ships the checks of its own parts |
  | `Changes` | Contract snapshots per release and their diff |
  | `Inbound` | Webhooks, files and mails partners send: sources, receptions, handlers, polling, replay |
  | `Dashboard` | Server-rendered operator UI |

- Dependencies point one way: every module may depend on `Core`, `Dashboard` may depend on every module, nothing depends on `Dashboard`, and feature modules do not depend on each other except through `Core` interfaces, or on `Auth` for the `Consumer` that rate limiting and monitoring key on. `Changes` compares the documents `Docs` produces and measures impact with `Monitoring`.
- Inside a module, keep layers apart: public API (attributes, interfaces, value objects), compile time (metadata extraction, compiler passes, cache warmers), runtime (listeners, controllers, services) and infrastructure (storage adapters).
- Reflection happens at compile time only: the request path reads compiled metadata. No reflection, no metadata parsing and no container lookups by string on the hot path; a light request path is the selling point.
- Every module except `Core` can be disabled in `tollbooth.*` config, and a disabled module registers no service.
- Prefer Symfony components (HttpKernel argument resolvers, Serializer, Validator, RateLimiter, Messenger) over custom infrastructure.

### HTTP contract

- Errors are RFC 9457 `application/problem+json`.
- Every response of a rate-limited endpoint carries `RateLimit-Policy` and `RateLimit` headers, not only 429s. A 429 adds `Retry-After` and a `limiters` list in its problem body. Legacy `X-RateLimit-*` headers are opt-in.
- Request bodies are never stored by default. Secrets in headers are redacted before anything is stored.
- API keys are stored hashed and shown once.

### Dashboard

- Twig, rendered on the server. Small vanilla JS modules only where a screen needs it (diagram layout, live tail). Assets ship prebuilt in the bundle: the host has no build step.
- `public/dashboard.css` and `public/dashboard.js` hold only what Tollbooth alone draws; the CSS sits in `@layer switchyard`, after switchyard-ui. A building block a second product needs moves to switchyard-ui.
- Pages extend switchyard-kit's shell through `layout.html.twig`. The menu comes from `Dashboard\Suite\TollboothNavigation`, the brand and version from `Dashboard\Suite\TollboothProduct`.
- Routes live under `/switchyard/tollbooth/{group}/{screen}`; `/_tollbooth` redirects there. Protecting them is the host firewall's job; the README documents it and the Health module checks it.

## Storage

The database is optional and per feature (stored API keys, stored plans, monitoring, inbound), each feature on its own `connection` with its own `table_prefix`. Tables follow the suite's conventions (`docs/storage.md` in switchyard): dates in switchyard-kit's `utc_datetime_immutable` (written and read in UTC), structured data in `json`, flags in `boolean`, foreign keys inside a feature only. Exception: the monitoring keys `occurred_at` (milliseconds) and `minute` stay integers. Each feature's tables are declared in its `*Schema` class (extending `Core\Doctrine\TollboothSchema`), which `switchyard:setup` and the feature's setup command both run; a change that converts existing rows is an `UpgradeStep` there, named after the version and the feature (unique within the product). Hand-written SQL takes table names from the configured prefix, never literals. Heavy dependencies (Doctrine, Redis, OpenTelemetry) stay in `suggest`, never in `require`.

## Suite conventions

- Everything Tollbooth puts in the host is prefixed `tollbooth`: services, parameters, routes (`tollbooth_*`), tables (`tollbooth_*`), transports, cache pools, commands (`tollbooth:*`), translation domain `tollbooth`.
- Back office drawn only with switchyard-ui components (`sy-*` classes, `sy_*` helpers, `--sy-*` tokens). Check `../switchyard/docs/design/ui-catalog.html` and `suite-pages.html` before drawing a screen.
- States map to tones (ok, running, waiting, warning, bad, neutral, info, off), never to colours.
- A product named on a screen shows its mark (`sy_product()`). Confirmations use `sy-dialog`, never the browser's `alert()` or `confirm()`.
- Roles: `ROLE_TOLLBOOTH_VIEWER`, `ROLE_TOLLBOOTH_OPERATOR`, plus `ROLE_SWITCHYARD_ADMIN`.
- Shortcuts shown: `Ctrl K` (suite search), `/` (page filter). Never `⌘`.
- Every visible string goes through translations, in English and French, with stable keys grouped by screen (`dashboard.map.title`).
- A product never depends on another product: what two products share goes through switchyard-contracts, what appears in the back office through switchyard-kit. Heavy optional dependencies stay in `suggest`, and their adapters are registered only when the library is installed.

## Public API and versioning

Semantic Versioning. The public API is listed in the README's *Public API* section: attributes, interfaces and value objects meant for host code, `tollbooth.*` configuration keys, the HTTP contract API clients see (status codes, headers, problem details shape, envelopes), console command names and options. Everything else is `@internal` and may change in any release.

- Removing or renaming a public class, attribute, interface method, configuration key, command or option is major.
- Adding a method to an interface hosts implement is major, unless it comes with a default.
- Changing the HTTP contract that API clients see (header names, problem shape, envelope layout) is major.
- New classes, attributes, optional configuration keys, commands and options are minor. Fixes and refactors that keep the public API are patches.
- While the version is `0.x`, a minor may break; its changelog then says so under *Upgrade notes*.

## Code style

- PHP 8.4. `declare(strict_types=1)`, constructor promotion, enums, `final` classes, `readonly` wherever possible.
- Everything in English: code, configuration keys, translation keys, commits.
- Comments say why, never what. PHPDoc only for what PHP types cannot express: generics, array shapes, `@internal`.
- php-cs-fixer with the `@Symfony` rule set, PHPStan at level max, deptrac for the module boundaries.
- Listeners, controllers and handlers stay thin. Logic lives in small services named after their intent, with constructor injection.

## Tests

- Unit tests for code that carries logic: metadata extraction, conventions, header formatting, diff computation, aggregation. No tests for getters or trivial wiring.
- Functional tests through a test kernel for the wiring, the HTTP contract (it is public API) and the screens.
- Layout: `tests/Unit`, `tests/Functional`, `tests/Fixtures`.
- Benchmarks with phpbench will guard an overhead budget on the request path.
