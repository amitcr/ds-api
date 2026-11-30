# api — Developer Guide (`amitcr/ds-api`)

Standalone PHP backend + CLI/cron/queue worker. A **hand-rolled Laravel-flavored micro-framework** (NOT real Laravel): it uses Illuminate Eloquent + HTTP client via Composer, but implements its own `Router`, `Request`, `Response`, `DB`, `Queue`, `Config`, `Logger`, `CronKernel`, `Schedule`, and mail layer under `app/Core/`. Served by Apache at `/api/` (docroot `public/`, routed by the site `.htaccess` → `api/public/index.php`). Reads/writes the **same MySQL DB** as the two WP plugins (prefix `wp_9gnezu5an8_`, applied by the connection).

- **Coding rules:** [`../../.claude/rules/api.md`](../../.claude/rules/api.md)
- **Business flags/gates:** [`../../.claude/RULES_AND_FLAGS.md`](../../.claude/RULES_AND_FLAGS.md)
- **Target PHP 8.5** · scoring is **GraphQL only** (`X-Lang` for translated content, pattern titles included) · `.env` and `vendor/` are gitignored, `composer.lock` is tracked (run `composer install`; `--no-dev` on servers).

## Request lifecycle
`public/index.php` → `bootstrap.php` (PSR-4 autoload `App\` → `app/`, `.env`) → `DB::init()` + `Mail::init()` → `app/routes.php` (all under `/v1`) → `$router->dispatch()`. Controllers (`app/Controllers/`) → Services (`app/Services/`) → Eloquent Models (`app/Models/`). Middleware: `CorsMiddleware`, `JwtMiddleware` (attaches payload to `$request->tokendata`), `RateLimitMiddleware`.

## CLI / cron / queue
`php artisan <cmd>` → `App\Console\Kernel`. Register commands in **`app/Console/Kernel.php`** (`commands()` + `schedule()`). `php artisan schedule:run` (system cron) runs due tasks; `php artisan queue:work` processes `jobs` (required for PDF generation). Active scheduled commands (see `Kernel.php`): `emails:coupon-expire-reminder`, `emails:auto-recharge-reminder`, `coupons:coupon-auto-recharge`, `coupons:expire-status`, `assessments:abandoned-followup`, `assessments:generate-report`, `assessments:delete-duplicates`, `emails:send-reminders`. Files prefixed `opt-` are experimental and NOT wired into the Kernel.

---

## Appendix A — File structure

```
public/index.php            # HTTP front controller
public/app.php              # bootstrap for CLI (artisan)
artisan                     # CLI entry → Console\Kernel
bootstrap.php               # PROJECT_ROOT + plugin-dir constants, autoload, .env
composer.json / vendor/     # illuminate/database + http, guzzle, stripe, aws-sdk, mailjet, html2pdf (vendor gitignored)
.env                        # DB_*, JWT_SECRET, APP_ENV, GRAPHQL_*, mail/AWS/Mailjet (gitignored)
config/                     # app.php, database.php, mailer.php, graphql.php (each returns array from getenv())
app/
  routes.php                # all routes, under /v1
  Core/                     # Router, Request, Response, DB, Queue, Config, Logger, CronKernel, Schedule, ScheduleTask,
                            #   CronExpression, CommandInterface, JobInterface, Controller, JsonToObjectCast, Mail/
  Controllers/              # HTTP controllers + ScoringEngine/ (the routed self/needs-assessment endpoints, over GraphQL)
  Services/                 # business services; Api/ (scoring-engine GraphQL services; Http/BaseHttpService holds the BaseGraphQLService client), Mailjet/
  Models/                   # Eloquent models (extend BaseModel) — see mapping below
  Middleware/               # Cors, Jwt, RateLimit
  Jobs/                     # GenerateReportJob, SendEmailJob (queue payloads)
  Console/                  # Kernel.php (schedule + register), Commands/, QueueWorkerCommand
  Helpers/helpers.php       # global helpers incl. WP-shim funcs (get_settings_option, maybe_unserialize, …)
  Support/  Traits/
resources/views/            # PDF/report + mail HTML templates (also PROJECT_ROOT/api/resources/views/)
logs/                       # API logs
```

---

## Appendix B — Database schema (model → table map)

The API has **no schema management** — it reads the WP-created tables via Eloquent. Model `$table` is written **without** the WP prefix (the connection prepends `DB_PREFIX`). Full column definitions live in the plugins' `docs/README.md` Appendix B (the plugins own `CREATE TABLE`); core WP tables are standard.

| Model | Table (`$table`) | Owner / schema |
|---|---|---|
| `AssessmentModel` | `mytemp_assessments` | P1 |
| `AssessmentPaymentModel` | `mytemp_assessment_payments` | P1 (`class-payments-db.php`) |
| `ParticipantModel` | `mytemp_participants` | P1 |
| `ParticipantSessionModel` | `mytemp_participant_sessions` | P1 |
| `PaymentMethodModel` | `mytemp_payment_methods` | P1 |
| `TransactionModel` | `mytemp_transactions` | P1 |
| `JobModel` | `jobs` | P1 (queue, no sub-prefix; status enum has no `held`) |
| `TestingReportModel` / `VariationModel` / `TestingEntryModel` | `mytemp_testing_reports` / `mytemp_testing_report_variations` / `mytemp_testing_variation_entries` | A/B testing (verify columns on live DB) |
| `CouponModel` | `affcp_wp_coupons` | P2 |
| `CouponDetailModel` | `affcp_coupon_details` | P2 |
| `CouponTrackingModel` | `affcp_coupons_tracking` | P2 |
| `CouponManagerModel` | `affcp_coupon_managers` | P2 |
| `AffiliateModel` | `affcp_wp_affiliates` | P2 |
| `CompanyModel` | `affcp_wp_companies` | P2 |
| `AssessmentRelationshipModel` | `affcp_assessment_relationship` | P2 |
| `OffloadSESModel` | `oses_emails` | WP Offload SES plugin |
| `OptionsModel` / `PostModel` / `UserModel` / `UserMetaModel` | `options` / `posts` / `users` / `usermeta` | WordPress core |

See the two plugin `docs/README.md` files for the authoritative column lists of the `mytemp_*` and `affcp_*` tables.
