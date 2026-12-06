@verbatim
## Laravel Simple Surveys (`danielcristeaa/laravel-simple-surveys`)

This project uses **Laravel Simple Surveys** for code-first, targeted in-app surveys with a drop-in Blade widget, headless JSON API, and protected Admin Results Dashboard.

- **Register surveys in `AppServiceProvider::boot()`** (or a dedicated service provider) using `SimpleSurveys::register(Survey::make('key')->...)` or a `SurveyDefinition` class (`php artisan make:survey`).
- **Mount the customer widget once** before `</body>`: `<x-simple-surveys::widget />` (or `<x-simple-surveys::widget dynamic />` for Inertia.js / Livewire `wire:navigate` SPAs). It renders nothing for guests.
- **Authorize the Admin Dashboard** (`/simple-surveys/admin`) via the `viewSimpleSurveys` Gate in `AppServiceProvider::boot()`.
- **Style without `!important`:** Override `--lss-*` CSS custom properties on `.lss-root` or `[data-lss-survey="key"]` (publish starter CSS with `php artisan vendor:publish --tag="simple-surveys-styles"`).
- **Load the `simple-surveys` skill** whenever creating surveys, configuring targeting, styling widgets, integrating headless endpoints, webhooks/notifications, localization, or querying survey results.
@endverbatim
