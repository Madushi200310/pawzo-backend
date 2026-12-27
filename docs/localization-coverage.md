# Localization coverage audit

The API middleware resolves English, Sinhala, or Tamil per request and restores the previous locale after handling the response. Its response catalog localizes exact server-generated `message` strings and exact strings nested under `errors`; response keys, values, and status codes are unchanged. `tests/Feature/LocalizationTest.php` checks locale precedence, fallback, isolation, response shape, login behavior, Unicode decoding, and catalog-key parity.

| Implemented module | Coverage in this branch | Remaining work |
| --- | --- | --- |
| Authentication and registration | Static messages, login failures, interpolated social login responses, OTP email subject/body | Other custom OTP validation text |
| Profile, password, avatar, pets, pet reports | Static response messages and selected custom validation/authorization messages | Some custom validation text |
| Health records, vaccinations, reminders, medication | Static response messages and several custom validation messages | Remaining custom validation text; freeform reminder content |
| Lost pets, found pets, stray reports, matching | Static response messages and photo validation messages | Other service validation messages |
| Marketplace, products, pet listings, orders, businesses | Static response messages and common order/category/business errors | Remaining workflow validation messages |
| Services, bookings, rentals, rental requests | Static response messages and common booking/rental errors | Remaining workflow validation messages |
| Reviews, complaints, moderation | Static response messages, selected abort messages, and common complaint/review errors | Remaining custom moderation validation text |
| Admin and account management | Static response messages, user-name interpolation, and notification count pluralization | Some custom validation messages and dynamic workflow text |
| Notifications | Endpoint messages; smart-match, vaccination, medication, rental, business, and service moderation notifications render by request locale | Admin-authored announcement text and freeform reminder content remain as supplied/stored |
| Chatbot | Exact static endpoint response messages | AI/rule-generated conversational text is not localized |
| Email | OTP verification and reset subject/body | Other email templates, if added, need localized resources |

## Audit limitations

The audit covers server response literals and the existing modules found under `app/`. A regression test checks every static literal in an application `message` field against all three `responses.php` catalogs. Interpolation placeholder tests cover response messages, email, and notification resources. This is not a claim that every user-facing string is translated: some custom validation messages, freeform content, and chatbot responses still need locale-aware translation. Laravel's English fallback serves validation rules without an explicit Sinhala or Tamil entry.

No database field or stored notification content was rewritten. Generated notifications use their existing type and structured data to render translated text at response time. Admin-authored announcement content and user-authored reminder text are preserved as entered.
