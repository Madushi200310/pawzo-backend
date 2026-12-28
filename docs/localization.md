# API localization

The API supports English (`en`), Sinhala (`si`), and Tamil (`ta`). English is the configured default and fallback. The API middleware selects one locale for each request and restores the prior application locale after the response.

Clients can send `X-Locale: si` (or `si-LK`) to select a language. When that header is absent or unsupported, the middleware checks `Accept-Language`, orders supported languages by their `q` values, and normalizes regional tags such as `ta-LK` to `ta`. Requests without a supported language use English.

Laravel translation resources live in `lang/{locale}`. Validation errors retain the existing JSON keys and HTTP status codes; only their readable text and field labels are translated. Add new user-facing response messages to `messages.php` for all three locales and use translation keys in application code. Omitted translation keys use Laravel's English fallback.

Run the localization regression tests with:

```sh
php artisan test tests/Feature/LocalizationTest.php
```
