# Changelog

All notable changes to `laravel-simple-surveys` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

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

[Unreleased]: https://github.com/danielCristeaa/laravel-simple-surveys/compare/v1.0.0...HEAD
[1.0.0]: https://github.com/danielCristeaa/laravel-simple-surveys/releases/tag/v1.0.0
