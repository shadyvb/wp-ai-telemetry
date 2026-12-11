# wp-ai-telemetry tests

## Prerequisites

- Docker and [wp-env](https://developer.wordpress.org/block-editor/reference-guides/packages/packages-env/).
- **Standalone clone:** from this plugin directory run `composer install`, `npm ci`, and `npx wp-env start`. The local `.wp-env.json` mounts this plugin and clones **`WordPress/ai-provider-for-openai`** from GitHub (full plugin with `plugin.php`); see `CONTRIBUTING.md`.
- **Monorepo:** you can keep using the parent `.wp-env.json` that mounts `./wp-ai-client` and `./ai-provider-for-openai` as siblings instead of vendor paths.
- A `.env` file in the **plugin root** (next to `composer.json`). Copy `.env.example` and set variables for functional tests (`OPENAI_API_KEY`, `OTLP_ENDPOINT`, `OTLP_AUTH_USERNAME`, `OTLP_AUTH_PASSWORD`, `OTEL_BACKEND_PUBLIC_BASE_URL`).
- Optional: to run the functional tests against an OpenAI-compatible endpoint instead of OpenAI (for example a LiteLLM proxy in front of GLM), also set `OPENAI_BASE_URL` and `OPENAI_MODEL`, and put that endpoint's key in `OPENAI_API_KEY`. The endpoint must serve `GET /models` and `POST /responses`, because the OpenAI provider uses the Responses API. The bootstrap routes the provider there with the `ai_provider_for_openai_api_profile` filter (`tests/Support/OpenAiCompatibleProfile.php`). In CI these come from the repository secrets of the same names.
- **PHPUnit 9.x** + **Yoast PHPUnit Polyfills** (see `composer.json`).

## Commands

From the **plugin directory** (where `composer.json` lives):

```bash
composer install
```

Run PHPUnit **inside** wp-env `tests-cli`:

```bash
npx wp-env run tests-cli --env-cwd=wp-content/plugins/wp-ai-telemetry ./vendor/bin/phpunit -c phpunit.xml.dist --testsuite=unit
npx wp-env run tests-cli --env-cwd=wp-content/plugins/wp-ai-telemetry ./vendor/bin/phpunit -c phpunit.xml.dist --testsuite=functional
npx wp-env run tests-cli --env-cwd=wp-content/plugins/wp-ai-telemetry ./vendor/bin/phpunit -c phpunit.xml.dist
npx wp-env run tests-cli --env-cwd=wp-content/plugins/wp-ai-telemetry ./vendor/bin/phpunit -c tests/phpunit/multisite.xml
```

Integration suite (no API keys, no OTLP backend). It sends prompts through the WP AI Client of the running WordPress with a scripted model (`tests/Support/FakeTextModel.php`) and checks the spans in memory (`tests/Support/SpanCapture.php`):

```bash
npx wp-env run tests-cli --env-cwd=wp-content/plugins/wp-ai-telemetry ./vendor/bin/phpunit -c phpunit-integration.xml.dist
```

### Other WordPress versions

CI runs the integration and unit suites on WordPress 6.8, 6.9, 7.0, 7.1, 7.2 and trunk (`.github/workflows/wp-versions.yml`). To do the same locally for one version:

```bash
tests/bin/test-wp-version.sh 7.2      # or 6.9.12, 7.0.9, trunk, ...
rm .wp-env.override.json && npx wp-env start --update   # back to the default environment
```

On 6.x the bundled standalone WP AI Client is used (with `patches/wp-ai-client-prompt-builder-event-dispatcher.patch`). On 7.0+ the script removes it from `vendor/` so core's client is tested, as in the release zip; run `composer install` to restore it.

Telemetry-disabled case (separate bootstrap):

```bash
npx wp-env run tests-cli --env-cwd=wp-content/plugins/wp-ai-telemetry ./vendor/bin/phpunit -c phpunit-disabled.xml.dist
```

Regenerate observation golden files after intentional telemetry or mapping changes:

```bash
npx wp-env run tests-cli --env-cwd=wp-content/plugins/wp-ai-telemetry php tests/bin/record-observations-fixtures.php
# or
composer record-functional-fixtures
```

Then review `git diff tests/fixtures/observations/` and commit.

## Layout

| Path | Role |
|------|------|
| `tests/phpunit/bootstrap.php` | WordPress test bootstrap, `.env` → options, test abilities |
| `tests/phpunit/bootstrap-telemetry-disabled.php` | Same stack, telemetry `enabled` off |
| `tests/phpunit/multisite.xml` | Multisite harness (`@group ms-required`) |
| `tests/phpunit/includes/` | `TestEnv`, observations REST client + normalizer |
| `tests/phpunit/tests/` | PHPUnit test classes |
| `tests/fixtures/observations/*.json` | Normalized observation snapshots |
| `tests/bin/record-observations-fixtures.php` | Refreshes fixtures |

Functional tests hit **real** OpenAI and your OTLP-backed observability stack; they are slow and require valid credentials.

## Running the functional tests against another provider

The functional tests are provider-neutral: set `AI_TEST_PROVIDER` to `openai`, `anthropic` or `google`
and `AI_TEST_API_KEY` to that provider's key (see `.env.example`). `AI_TEST_BASE_URL` sends the
provider's requests to a compatible gateway such as LiteLLM instead (OpenAI through its API profile
filter, Anthropic and Google through a test-only `pre_http_request` redirect).

Each provider/model combination has its own fixture set in `tests/fixtures/observations/<set>/`
(`AI_TEST_FIXTURES`, default the provider id), because span names, finish reasons and the number
of model turns legitimately differ between providers. A missing or mismatching fixture prints the
actual normalized trace between `[fixture-actual:...]` markers so it can be reviewed and committed.

CI runs one functional job per provider; a job is skipped when its key secret is not set.

## Tracing / functional tests failing?

1. **`.env` location** — File must be `wp-ai-telemetry/.env` (next to `composer.json`), not the monorepo root. wp-env mounts that folder as `wp-content/plugins/wp-ai-telemetry/`.

2. **All five variables** — `AI_TEST_API_KEY` (or `OPENAI_API_KEY` for openai), `OTLP_ENDPOINT`, `OTLP_AUTH_USERNAME`, `OTLP_AUTH_PASSWORD`, `OTEL_BACKEND_PUBLIC_BASE_URL` must be non-empty or the bootstrap throws before tests run.

3. **Langfuse: two different bases**
   - **`OTLP_ENDPOINT`** — Ingestion base (plugin adds `/v1/traces`). Example: `https://cloud.langfuse.com/api/public/otel` (EU) or `https://us.cloud.langfuse.com/api/public/otel` (US).
   - **`OTEL_BACKEND_PUBLIC_BASE_URL`** — API origin for **listing** traces (no path suffix). Example: `https://cloud.langfuse.com` or `https://us.cloud.langfuse.com`.
   - **Auth** — Use Langfuse **public key** as username and **secret key** as password for both OTLP and REST.

4. **Region mismatch** — EU keys with US host URLs (or the reverse) will fail export or REST lookups.

5. **wp-config constants** — If you define `WP_AI_TELEMETRY_*` in a config loaded by the test site, they **override** options merged from `.env` and can break functional tests. Unset or align them with `.env`.

6. **Polling** — Tests poll the public API at most **`ObservationsRestClient::PUBLIC_API_POLL_MAX_ATTEMPTS` (5)** times (2s apart). If Langfuse is slow to index, temporarily raise that constant in `tests/phpunit/includes/ObservationsRestClient.php`.

7. **Manual wp-admin** — For a real site (not PHPUnit), enable telemetry and set the same OTLP base under **Settings → AI Telemetry**; mismatched or empty endpoint disables export.
