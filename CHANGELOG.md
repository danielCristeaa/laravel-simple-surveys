# Changelog

All notable changes to `laravel-simple-surveys` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.1.0] - 2026-12-02

### Added
- Additive migration (`add_status_override_to_simple_surveys_table.php.stub`) adding nullable `status_override` on `simple_surveys` to separate manual admin lifecycle overrides from derived code/schedule status (#30).
- Separate read (`simple-surveys-read`) and write (`simple-surveys-write`) customer rate-limit buckets with optional array configuration (`'throttle' => ['read' => '120,1', 'write' => '60,1']`) so SPA navigation cannot exhaust submission quota (#36).
- Timestamped webhook signatures (`X-Simple-Surveys-Timestamp` + HMAC-SHA256 over `"{$timestamp}.{$jsonBody}"`), stable `X-Simple-Surveys-Delivery` UUID idempotency header across retries, and `DispatchSurveyWebhookJob::verifySignature()` replay-safe helper (#40).
- MySQL 8.0 and PostgreSQL 16 test matrix jobs in GitHub Actions CI (#31).
- Complete `conditions`, `radio`, and `checkbox` support in the headless React widget example, plus documentation notes clarifying `?url=` client-side targeting and free-text retention during anonymization (#37).

### Changed
- `SurveySynchronizer::sync()` now diffs survey and question attributes in memory before writing, eliminating redundant `INSERT`/`UPDATE` queries on unchanged definitions during user lifecycle events (#35).
- `SurveySubmissionController` no longer persists all-null `SurveyAnswer` rows for hidden conditional or unanswered optional questions (#39).
- Extracted `SurveyInteractionHelper` to deduplicate auth, survey lookup, eligibility checks, transaction retries, and JSON/redirect responses across customer write controllers (#43).
- Declared all directly used `illuminate/*` packages explicitly in `composer.json` (#41).

### Fixed
- Prevented synced surveys from getting permanently stuck in `Draft` (e.g. after editing appearance) or `Closed` (after extending `endsAt` in code), and ensured admin **Re-open** overrides `->closed()` in code (#30).
- Fixed PostgreSQL 500 error when searching admin responses by `respondent_id` (`CAST("respondent_id" AS TEXT) ILIKE ?`) (#31).
- Enforced `^[a-z0-9][a-z0-9_-]*$` key validation in `Survey::make()`, `Question`, and `make:survey`, and removed lossy `Str::slug()` from widget DOM IDs so `a_b` and `a-b` stay distinct (#32).
- Guarded admin query parameters in `SurveyResultsController` against array inputs (e.g. `?q[]=x`) to prevent `Array to string conversion` 500 errors (#33).
- Fixed response detail slide-over drawer right-edge clipping in the Admin Dashboard (#29).
- Returned an Inertia external redirect (`409` + `X-Inertia-Location`) for authorized Inertia GET requests to admin Blade routes (#28).

### Security
- Enforced default input length bounds (`5000` chars on `text`/`textarea` without `->maxLength()`, `max:100` items / `500` chars per item on optionless `checkbox` arrays) and capped tracking `url` values to `2048` characters (#34).
- Keyed `Widget::hashRespondent()` with HMAC-SHA256 using `config('app.key')` instead of unsalted SHA-256 (#38).

## [1.0.0] - 2026-11-30

### Added
- Code-first fluent `Survey`, `Question`, and `SurveyDefinition` API with 8 input types (`text`, `textarea`, `number`, `select`, `radio`, `checkbox`, `rating`, `boolean`), rating scale anchor labels (`->scaleLabels()`), `Question::nps()` shorthand, and conditional follow-up visibility (`->when(...)`).
- Drop-in `<x-simple-surveys::widget />` Blade component with zero JS build step, zero-specificity `:where(...)` CSS defaults, WCAG AA accessibility (`aria-modal` & modal focus trap, focus restoration, `<fieldset>`/`<legend>` choice grouping, `aria-invalid`/`aria-describedby`/`aria-live` error linkage), strict CSP nonce support (automatic `Vite::cspNonce()`, `SimpleSurveys::resolveCspNonce()`, `nonce` prop, zero inline `style`/event attributes), light/dark/auto themes, 5 placements (including centered modal), banner icon presets/custom assets, and Inertia/Livewire `dynamic` SPA mode.
- Global and per-survey styling via public `--lss-*` CSS custom properties, publishable starter stylesheet (`simple-surveys-styles`), and Admin **Appearance** live preview editor.
- Eloquent (`->target(...)`), user predicate (`->targetUser(...)`), route/path (`onRoutes`, `onPaths`), schedule (`startsAt`, `endsAt`, `activeBetween`, enforced at runtime for synced surveys while preserving manual admin overrides), priority, and dismissal re-prompt cooldown targeting.
- Headless JSON API endpoints (`eligible`, `widget`, `impression`, `open`, `responses`, `dismiss`) with configurable auth guards (`sanctum`, `api`, etc.), configurable rate limiting (`routes.throttle`), graceful `409 Conflict` concurrent-submission handling, and `duration_ms` tracking.
- Protected Admin Results Dashboard (`/simple-surveys/admin`) gated by `viewSimpleSurveys` with funnel metrics, inline SVG charts, searchable & cross-filterable response table, slide-over detail drawer, Light/Dark mode, formula-safe UTF-8 BOM CSV export, and lifecycle controls (Close, Re-open, Reset).
- Programmatic PHP results API (`SimpleSurveys::summaries()`, `SimpleSurveys::results()`, `SimpleSurveys::exportCsv()`, lifecycle methods), GDPR privacy helpers (`SimpleSurveys::forgetRespondent()`, `SimpleSurveys::anonymizeRespondent()`, optional `HasSurveyResponses` trait), and Artisan commands (`make:survey`, `simple-surveys:sync`, `simple-surveys:results`, `simple-surveys:translations`).
- Multi-language support with publishable widget UI strings, `lang/{locale}/simple-surveys.php` scaffolding (including rating scale anchor labels), and automatic respondent `locale` recording.
- Funnel telemetry (`impressions`, `opens`, `dismissals`, `responses`), tracking context cookies & resolver (`resolveTrackingContext`), browser `CustomEvent`s, signed lifecycle webhooks (`seen`, `opened`, `dismissed`, `submitted`), and submission notifications (Mail, Slack, custom channels).
- Consolidated single database migration stub (`create_simple_surveys_tables.php.stub`) supporting `id`, `uuid`, and `ulid` polymorphic respondent keys and configurable secondary database connections (`simple-surveys.connection`).

[Unreleased]: https://github.com/danielCristeaa/laravel-simple-surveys/compare/v1.1.0...HEAD
[1.1.0]: https://github.com/danielCristeaa/laravel-simple-surveys/compare/v1.0.0...v1.1.0
[1.0.0]: https://github.com/danielCristeaa/laravel-simple-surveys/releases/tag/v1.0.0
