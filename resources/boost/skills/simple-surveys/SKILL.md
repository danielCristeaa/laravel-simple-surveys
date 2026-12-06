---
name: simple-surveys
description: >-
  Work with danielcristeaa/laravel-simple-surveys in a host Laravel application:
  define code-first surveys and conditional questions, scaffold SurveyDefinition
  classes, configure Eloquent/user/page targeting and schedules, mount the Blade
  or dynamic SPA widget, integrate headless JSON endpoints, customize styling via
  --lss-* CSS custom properties, protect the Admin Results Dashboard, configure
  localization, webhooks, notifications, analytics, and GDPR privacy helpers.
---

# Laravel Simple Surveys

Use this skill when working with `danielcristeaa/laravel-simple-surveys` in a Laravel application (PHP 8.2+, Laravel 11/12/13).

For exhaustive method tables, all CSS tokens, JSON endpoints, and config keys, read `references/api-reference.md`.

## 1. Installation & Baseline Setup

```bash
composer require danielcristeaa/laravel-simple-surveys
php artisan vendor:publish --tag="simple-surveys-migrations"
php artisan migrate
# Optional:
php artisan vendor:publish --tag="simple-surveys-config"
php artisan vendor:publish --tag="simple-surveys-styles"
```

Authorize the Admin Dashboard (`/simple-surveys/admin`) in `AppServiceProvider::boot()`:

```php
use Illuminate\Support\Facades\Gate;

Gate::define('viewSimpleSurveys', fn ($user): bool => (bool) $user->is_admin);
```

## 2. Defining & Registering Surveys

Register surveys in `AppServiceProvider::boot()` (or a dedicated service provider). Keys (`Survey::make('...')` and `Question::*('...')`) must match `/^[a-z0-9][a-z0-9_-]*$/`.

### Inline Fluent Definition

```php
use DanielCristea\SimpleSurveys\Facades\SimpleSurveys;
use DanielCristea\SimpleSurveys\Question;
use DanielCristea\SimpleSurveys\Survey;
use Illuminate\Database\Eloquent\Builder;

SimpleSurveys::register(
    Survey::make('onboarding-feedback')
        ->title('Quick Onboarding Survey')
        ->banner('Got 30 seconds? Help us improve onboarding!')
        ->description('Your feedback directly shapes our roadmap.')
        ->icon('sparkles') // built-in preset, "none" / withoutIcon(), or public/ .png/.svg path
        ->priority(10)
        ->repromptAfterDays(14)
        ->target(fn (Builder $query) => $query->where('created_at', '<=', now()->subDays(7)))
        ->onRoutes(['dashboard', 'projects.*'])
        ->questions([
            Question::rating('experience', 'How would you rate your experience?')
                ->scale(1, 5)
                ->scaleLabels('Poor', 'Excellent')
                ->required(),
            Question::textarea('low_score_reason', 'What could we have done better?')
                ->when('experience', '<=', 3)
                ->required(),
            Question::boolean('recommend', 'Would you recommend us to a colleague?')
                ->required(),
        ])
);
```

### Class-Based `SurveyDefinition`

Prefer dedicated classes for larger surveys:

```bash
php artisan make:survey OnboardingFeedbackSurvey
php artisan make:survey NpsPulseSurvey --nps --key=nps-pulse
```

Implement `DanielCristea\SimpleSurveys\Contracts\SurveyDefinition` (`public function definition(): Survey`) and register by class name:

```php
SimpleSurveys::register(\App\Surveys\OnboardingFeedbackSurvey::class);
```

### Question Types & Conditional Logic

- **Types:** `Question::text()`, `textarea()`, `number()`, `select()`, `radio()`, `checkbox()`, `rating()` (default 1–5), `nps()` (rating 0–10 with default scale labels), `boolean()`.
- **Common modifiers:** `->required()`, `->optional()`, `->helpText('...')`, `->placeholder('...')`, `->options([...])`, `->min()`, `->max()`, `->step()`, `->maxLength()`, `->scale($min, $max)`, `->scaleLabels($minLabel, $maxLabel)`, `->rules([...])`.
- **Conditional follow-ups:** `->when('key', 'value')`, `->when('key', '<=', 3)`, `->whenIn('key', [...])`, `->whenNotIn(...)`, `->whenContains(...)`, `->whenNotContains(...)`. Multiple chained calls use logical `AND`; circular or unknown references throw an exception.

## 3. Targeting, Scheduling & Eligibility

- **Eloquent targeting:** `->target(fn (Builder $query) => ...)` runs against the authenticated user's model query.
- **Direct user predicate:** `->targetUser(fn ($user): bool => ...)` runs in PHP for logic that cannot be expressed in SQL.
- **Page / route rules:** `->onRoutes(...)`, `->exceptRoutes(...)`, `->onPaths(...)`, `->exceptPaths(...)` (all support wildcards like `billing.*` or `settings/*`). Exclusions take precedence over inclusions.
- **Scheduling & lifecycle:** `->startsAt(...)`, `->endsAt(...)`, `->activeBetween($start, $end)`, `->until(...)`, `->draft()`, `->closed()`.
- **Dismissal cooldown:** `->dismissible(false)` disables dismissal; `->repromptAfterDays($n)` / `->repromptAfterHours($n)` / `->repromptAfterMinutes($n)` / `->repromptAfter($interval)` re-prompts dismissed users after the cooldown. Completed surveys are never re-shown.
- **Priority:** Higher `->priority(int)` wins when multiple surveys are eligible for a user.

## 4. Mounting the Customer Widget

Drop into your main layout before `</body>`:

```blade
<x-simple-surveys::widget />
```

- **Inertia.js / Livewire (`wire:navigate`) SPAs:** Always use `<x-simple-surveys::widget dynamic />`. Dispatch `window.dispatchEvent(new CustomEvent('simple-surveys:refresh'))` if you need to re-check eligibility manually.
- **Optional attributes:** `position="bottom-right|bottom-left|top-right|top-left|center"`, `theme="light|dark|auto"`, `icon="chat|star|...|none|images/icon.svg"`, `survey="specific-key"`, `nonce="..."`.
- **Guests:** The widget renders nothing and runs 0 DB queries for unauthenticated users.

## 5. Styling & Appearance

Built-in widget rules use zero-specificity `:where(...)`, so override `--lss-*` custom properties cleanly without `!important`:

```css
/* Global override */
.lss-root {
    --lss-accent: #10b981;
    --lss-radius: 14px;
}

/* Per-survey override */
[data-lss-survey="onboarding-feedback"] {
    --lss-card-width: 440px;
}
```

Precedence (lowest to highest): built-in defaults → global CSS (`.lss-root` / `:root`) → per-survey CSS (`[data-lss-survey="key"]`) → Admin Dashboard **Appearance** tab overrides (saved per survey in DB; disable via `simple-surveys.admin.appearance_editor => false`).

## 6. Headless API, Results, Webhooks, Notifications & Privacy

- **Headless JSON API:** Configure `simple-surveys.routes.middleware` (e.g. `['api', 'auth:sanctum']`) and use `GET /simple-surveys/eligible`, `POST /simple-surveys/{surveyKey}/impression`, `/open`, `/responses`, `/dismiss`.
- **Programmatic Results & Lifecycle:** `SimpleSurveys::summaries()`, `SimpleSurveys::results('key', $perPage)`, `SimpleSurveys::close('key')`, `reopen('key')`, `reset('key')`, `exportCsv('key')`.
- **Webhooks & Notifications:** Configure globally in `config/simple-surveys.php` (`webhooks`, `notifications`) or per survey via `->webhook(...)`, `->withoutWebhooks()`, `->notifyMail(...)`, `->notifySlack(...)`, `->notifyUsers(...)`, `->notification(CustomNotification::class)`, `->withoutNotifications()`.
- **Localization:** Run `php artisan simple-surveys:translations --locales=de,fr` to scaffold `lang/{locale}/simple-surveys.php`.
- **Tracking & CSP:** `SimpleSurveys::resolveTrackingContext(fn ($request, $user) => [...])` and `SimpleSurveys::resolveCspNonce(fn () => Vite::cspNonce())`.
- **GDPR / Privacy:** Use the `HasSurveyResponses` trait on `User` (`$user->forgetSurveyData()`, `$user->anonymizeSurveyData()`) or `SimpleSurveys::forgetRespondent($user)` / `SimpleSurveys::anonymizeRespondent($user)`.

## 7. Artisan Commands

| Command | Purpose |
| :--- | :--- |
| `php artisan make:survey Name [--key=] [--nps] [--force]` | Scaffold a `SurveyDefinition` class |
| `php artisan simple-surveys:sync` | Sync registered surveys & questions to the database |
| `php artisan simple-surveys:results [key] [--json]` | Inspect funnel summaries or per-question results |
| `php artisan simple-surveys:translations [--locales=] [--source=] [--survey=] [--empty] [--prune]` | Export/scaffold survey translation files |

## Common Pitfalls

- **Registration timing:** Surveys must be registered during boot (`AppServiceProvider::boot()`), not lazily inside controllers or views, so routes, sync, translations, and admin views see them.
- **Invalid keys:** Survey and question keys must be lowercase (`a-z`, `0-9`, `-`, `_`) starting with a letter or digit — uppercase letters or spaces throw `InvalidArgumentException`.
- **SPA navigation:** Without `dynamic`, `<x-simple-surveys::widget />` only evaluates on full page loads and will not re-evaluate route/path targeting on Inertia/Livewire client navigations.
- **Custom database connection / UUID respondents:** Set `simple-surveys.connection` and `simple-surveys.respondent_key_type` (`id` | `uuid` | `ulid`) in `config/simple-surveys.php` *before* running `php artisan migrate`.
- **Testing:** Call `SimpleSurveys::clear()` between tests if registering ad-hoc surveys so registry/callbacks do not leak across test cases.
