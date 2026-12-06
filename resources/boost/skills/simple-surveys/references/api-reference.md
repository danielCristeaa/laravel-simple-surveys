# Laravel Simple Surveys — API & Reference

Reference companion for the `simple-surveys` Agent Skill (`danielcristeaa/laravel-simple-surveys`).

## Facade (`DanielCristea\SimpleSurveys\Facades\SimpleSurveys`)

| Method | Purpose |
| :--- | :--- |
| `register(Survey\|SurveyDefinition\|class-string<SurveyDefinition> $survey)` | Register a survey definition |
| `all()` / `active(?CarbonInterface $now = null)` | Retrieve all or active registered `Survey` instances |
| `find(string $key)` / `has(string $key)` | Look up a registered survey by key |
| `clear()` | Reset registry, tracking context, notifiable, and CSP nonce resolvers (useful in tests) |
| `forUser(?Authenticatable $user, ?CarbonInterface $now = null, ?PageContext $context = null)` | Highest-priority eligible `Survey` for a user |
| `eligibleFor(?Authenticatable $user, ...)` | All eligible surveys for a user |
| `isEligible(Survey\|string $survey, ?Authenticatable $user, ...)` | Check single-survey eligibility |
| `sync()` | Sync registered surveys & questions to DB |
| `summaries()` | Funnel summaries for all surveys (including archived) |
| `results(Survey\|string $survey, int $perPage = 15)` | Detailed metrics, charts data, locales, questions, and paginated responses |
| `close(Survey\|string $survey)` / `reopen(...)` / `reset(...)` | Lifecycle controls (close/reopen persist `status_override`; reset clears responses/telemetry) |
| `exportCsv(Survey\|string $survey, ?string $filename = null)` | Streamed CSV download (`StreamedResponse`) |
| `forgetRespondent(Model $respondent)` / `anonymizeRespondent(Model $respondent)` | Delete or anonymize a respondent's survey data |
| `resolveTrackingContext(?Closure $callback)` | Attach custom cohort/context metadata to events & responses |
| `resolveNotifiables(?Closure $callback)` | Resolve notifiable models globally for submission notifications |
| `resolveCspNonce(?Closure $callback)` / `cspNonce(?string $explicit = null)` | Resolve CSP nonce for widget & admin `<style>`/`<script>` tags |

## Question Condition Operators

Supported by `Question::when($questionKey, $operator, $value)` (and `QuestionConditionOperator` enum):

- Equality / inequality: `=`, `==`, `!=`, `<>` (2-arg shorthand `when('key', 'val')` uses `=`)
- Numeric comparisons: `>`, `>=`, `<`, `<=`
- Set membership: `in`, `not_in` (or `whenIn()` / `whenNotIn()`)
- Substring / checkbox membership: `contains`, `not_contains` (or `whenContains()` / `whenNotContains()`)

## Widget Component (`<x-simple-surveys::widget />`)

- `position`: `bottom-right` (default), `bottom-left`, `top-right`, `top-left`, `center`
- `theme`: `light` (default), `dark`, `auto`
- `icon`: preset (`chat`, `star`, `sparkles`, `megaphone`, `clipboard`, `heart`, `lightbulb`, `thumbs-up`, `bell`, `help`), `none`, or relative `public/` `.png`/`.svg` path
- `survey`: pin widget to a specific survey key
- `dynamic`: boolean — enables SPA fetch mode (`GET /simple-surveys/widget`) for Inertia/Livewire
- `nonce`: explicit CSP nonce override

## Customer & Headless Routes (default prefix: `simple-surveys`)

| Method & Path | Route Name | Notes |
| :--- | :--- | :--- |
| `GET /simple-surveys/eligible` | `simple-surveys.eligible` | JSON payload of eligible survey (`?survey=`, `?url=`); read throttle bucket |
| `GET /simple-surveys/widget` | `simple-surveys.widget` | Dynamic widget HTML fragment; read throttle bucket |
| `POST /simple-surveys/{surveyKey}/impression` | `simple-surveys.impression` | Record first impression |
| `POST /simple-surveys/{surveyKey}/open` | `simple-surveys.open` | Record widget open |
| `POST /simple-surveys/{surveyKey}/responses` | `simple-surveys.responses.store` | Submit answers (`answers`, optional `duration_ms`) |
| `POST /simple-surveys/{surveyKey}/dismiss` | `simple-surveys.dismiss` | Dismiss survey (optional `source`: `banner` \| `card`) |

## Admin Routes (default prefix: `simple-surveys/admin`, gate: `viewSimpleSurveys`)

- `GET /` (`simple-surveys.admin.index`)
- `GET /{surveyKey}` (`simple-surveys.admin.show`)
- `GET|PUT|DELETE /{surveyKey}/appearance` (`simple-surveys.admin.appearance.edit|update|reset`)
- `GET /{surveyKey}/export` (`simple-surveys.admin.export`)
- `POST /{surveyKey}/close|reopen|reset` (`simple-surveys.admin.close|reopen|reset`)

## Laravel Lifecycle Events

Namespace: `DanielCristea\SimpleSurveys\Events\`

- `SurveySeen`
- `SurveyOpened`
- `SurveyDismissed`
- `SurveySubmitted`

## Browser `CustomEvent`s

Dispatched on `window`:

- `simple-surveys:seen`
- `simple-surveys:opened`
- `simple-surveys:submitted`
- `simple-surveys:dismissed`
- `simple-surveys:error`

Trigger manual re-fetch in `dynamic` mode by dispatching `simple-surveys:refresh` on `window`.

## Public CSS Custom Properties (`--lss-*`)

Override on `.lss-root`, `:root`, or `[data-lss-survey="survey-key"]`:

- **Colors:** `--lss-accent`, `--lss-accent-hover`, `--lss-accent-soft`, `--lss-accent-ring`, `--lss-btn-text`, `--lss-bg`, `--lss-surface`, `--lss-border`, `--lss-text`, `--lss-muted`, `--lss-danger`, `--lss-danger-soft`, `--lss-danger-border`, `--lss-success`, `--lss-success-soft`
- **Dimensions:** `--lss-card-width`, `--lss-card-max-height`, `--lss-banner-max-width`, `--lss-offset`, `--lss-z-index`
- **Shape & Elevation:** `--lss-radius`, `--lss-btn-radius`, `--lss-input-radius`, `--lss-shadow`, `--lss-backdrop`
- **Typography:** `--lss-font-family`, `--lss-font-size`

## Publish Tags

- `simple-surveys-migrations` — database migrations
- `simple-surveys-config` — `config/simple-surveys.php`
- `simple-surveys-styles` — `resources/css/simple-surveys.css`
- `simple-surveys-views` — Blade views
- `simple-surveys-translations` — widget UI chrome translations (`lang/vendor/simple-surveys/`)

## Key `config/simple-surveys.php` Sections

- `connection` (`SIMPLE_SURVEYS_DB_CONNECTION`) — custom DB connection
- `tables` — customizable table names (7 tables)
- `respondent_key_type` — `id` | `uuid` | `ulid`
- `guard` — custom auth guard (default `null`)
- `routes` — `enabled`, `prefix`, `middleware`, `throttle` (`'60,1'`, `['read' => ..., 'write' => ...]`, named limiter, or `null`/`false`)
- `widget.icon` — default banner icon (`chat` by default)
- `translations` — `file` (`simple-surveys`), `locales` (`[]`)
- `tracking` — `impressions` (`true`), `cookies` (`[]`)
- `webhooks` — `enabled`, `url`, `events`, `secret`, `signature_header`, `headers`, `queued`, `queue`, `timeout`, `tries`, `backoff`
- `notifications` — `enabled`, `notification`, `channels`, `routes` (`mail`, `slack`), `queued`, `queue`, `slack_timeout`
- `admin` — `enabled`, `prefix`, `middleware`, `gate`, `appearance_editor`
