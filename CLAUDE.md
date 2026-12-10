# CLAUDE.md

Guidance for Claude Code (and any AI agent) working in this repository. Read this
first, then defer to `AGENT_CONTEXT.md` for the authoritative, always-current module
ledger. `README.md` is the human-facing overview and `CHANGELOG.md` records what
changed and why.

> **Source-of-truth order:** `AGENT_CONTEXT.md` (architecture law + live module state)
> → this file (how we work) → `README.md` → `CHANGELOG.md`. If this file and
> `AGENT_CONTEXT.md` ever disagree, `AGENT_CONTEXT.md` wins — update this file to match.

---

## 1. What this project is

A production-grade **e-commerce backend** built as a **modular monolith** on **Laravel 12 / PHP 8.2+**.
Every business domain lives in its own self-contained module under `Modules/` with hard
isolation boundaries, so the system can be split into microservices later without paying
the DevOps cost today.

| Layer | Technology |
|---|---|
| Framework | Laravel 12 |
| Language | PHP 8.2+ |
| Auth (authn) | Laravel Sanctum (token-based) |
| Auth (authz) | Spatie laravel-permission (RBAC, permission-based) |
| API docs | Dedoc Scramble (auto-generated, `/docs/api`) |
| Testing | PHPUnit 11 |
| Storage | Laravel `Storage`, local `public` disk via symlink |
| DB | SQLite local / in-memory for tests; MySQL/Postgres in prod |

---

## 2. Architecture: the Modular Monolith

Each folder in `Modules/` is an **independent bounded context** that owns its own models,
migrations, routes, business logic, and service provider. Treat each module as if it were
a separate service.

### The inviolable enclosure rules

1. **Hard module isolation.** A module is a black box to every other module.
2. **No model sharing.** A module **never** imports another module's Eloquent model,
   listens to another module's internal events, or runs raw DB joins against another
   module's tables.
3. **Cross-module communication only via Contracts + DTOs.** All interaction crosses the
   domain wall exclusively through published `Domain/Contracts/` interfaces resolved from
   the Laravel service container, returning immutable **DTOs** — never raw models.
   One addition: a module may also publish **integration events** in `Domain/Events/`
   carrying **primitives only** (ids, strings, numbers — never a model). These are public
   contract, like interfaces and DTOs; internal events stay private. Notification listens
   to them so business modules never depend on the Notification module.
4. **No cross-module DB joins.** Each module queries only its own tables.

### Module directory blueprint (DDD / Hexagonal)

```
Modules/
└── [ModuleName]/
    ├── Domain/
    │   ├── Models/        # Eloquent models — PRIVATE to this module
    │   ├── Contracts/     # Public interfaces other modules may depend on
    │   ├── DTOs/          # Immutable data carriers that cross the boundary
    │   └── Policies/      # Authorization policies
    ├── Application/
    │   └── Actions/       # Single-responsibility business-logic handlers
    └── Infrastructure/
        ├── Http/          # Controllers, Requests (validators), Resources, Middleware
        ├── Persistence/   # Migrations, Repositories, Seeders
        ├── Providers/     # Module service provider(s)
        └── Routes/        # Module route file(s)
```

### How a module wires into the app

- Namespacing is PSR-4: `Modules\` → `Modules/` (see `composer.json`).
- Each module has a `*ServiceProvider` registered in **`bootstrap/providers.php`**. When
  you add a new module, register its provider there.
- The provider's `register()` **binds Contract → concrete** (e.g.
  `$this->app->bind(CatalogManagerInterface::class, EloquentCatalogManager::class)`) and
  may register a child auth provider (e.g. `CatalogAuthServiceProvider`).
- The provider's `boot()` loads routes and migrations:
  `$this->loadRoutesFrom(__DIR__.'/../Routes/api.php')` and
  `$this->loadMigrationsFrom(__DIR__.'/../Persistence/Migrations')`.
- Module route files build their own full prefix, e.g.
  `Route::middleware('api')->prefix('api/v1/catalog')->group(...)`.

---

## 3. Inviolable engineering rules

These are non-negotiable. Violating one is a bug even if tests pass.

- **The Money Unit Rule (financial integrity).** Inside our own application, all monetary
  values (prices, discounts, taxes, totals, fees) are stored and processed as **raw
  integers in tomans**. **Floats are forbidden** for any financial field. External
  applications and payment providers use **rials**, so every integration boundary must
  explicitly convert application amounts from tomans to rials before sending them
  externally, and convert rial amounts back to tomans before bringing them into the
  application. Never apply an external-unit conversion to the persisted/application
  amount itself. For example, a Zarinpal amount must be sent as `amount * 10` because
  Zarinpal accepts rials while the application stores tomans. Keep conversion logic at
  the integration boundary and make the variable/unit explicit (for example,
  `$amountInRials`). Eloquent casts money columns to `integer`; the HTTP layer casts
  whole-number strings to `int` in `prepareForValidation()` before the `integer` rule
  fires so form-encoded requests work.
- **Loose Media coupling.** Tables outside the Media module **must not** use cascading FKs
  to the `media` table. Store the reference as a plain
  `unsignedBigInteger('media_id')->nullable()` column. The DB does not track storage
  drives.
- **Test-driven mutations.** Any code that mutates state (Actions, Repositories, Managers)
  **must** ship with matching Feature/Unit tests covering success **and** failure edge
  cases (validation, 404, invariant enforcement, 401/403).
- **Local-storage only.** The app uses Laravel's native `Storage` facade on the `public`
  disk via symlink (`php artisan storage:link`). No driver is persisted in the DB.
- **Public codes (customer-facing identifiers).** Every entity a customer might quote to support carries a
  code shaped `<namespace><segment>-<SUFFIX>` (`bdp-K92XMQ`, `bdo-Q8M2XC`, …). Build them **only** through
  `App\Support\PublicCodeGenerator` + `App\Support\PublicCodeEntity` — never hard-code a prefix like `'bdp'`.
  Models opt in with `App\Support\HasPublicCode`, which checks uniqueness against **that model's own table
  only**. Namespace comes from the required `PUBLIC_CODE_NAMESPACE` env key; suffixes are six CSPRNG
  characters from `23456789ABCDEFGHJKMNPQRSTUVWXYZ` (never derived from an id, hash, timestamp, or sequence).
  Codes are server-owned: never client-writable, never regenerated on update, never reused. They are additive
  — numeric ids remain the key for every FK, join, contract, admin filter, and scheduled job. Legacy product
  UUIDs, variant SKUs, and `SH-*` shipment codes were never rewritten and must keep resolving. Code search is
  exact and whole-string (never `LIKE`, never partial), and on `/orders` and the Address list it is always
  intersected with the caller's own rows. Customer `GET /addresses/{publicCode}` resolves the normalized exact
  `bda-XXXXXX` code and then applies the existing policy; numeric ids remain mandatory for Address mutations,
  checkout, Shipment eligibility, and admin routes. Full rules: `AGENT_CONTEXT.md` §2b.
- **Respect the module boundary in typehints.** Policies and cross-module code typehint
  against framework contracts (e.g. `Illuminate\Contracts\Auth\Access\Authorizable`),
  **never** another module's concrete model (e.g. `Modules\Identity\Domain\Models\User`).

---

## 4. How we code (conventions to mirror)

Match the surrounding code. Concrete patterns used throughout:

- **`declare(strict_types=1);`** at the top of new Application/Domain PHP files (see
  Actions). Match the file you're editing if it differs.
- **Constructor property promotion + `readonly`** for injected dependencies and DTO
  fields:
  ```php
  public function __construct(
      private readonly CatalogManagerInterface $catalog,
      private readonly MediaManagerInterface $media,
  ) {}
  ```
- **Actions** expose a single `handle(...)` method, are single-responsibility, and wrap
  multi-step writes in `DB::transaction(fn () => ...)`. They depend on **Contracts**, not
  concrete repositories.
- **DTOs** are immutable (`public readonly` props) and provide a static
  `fromModel(Model $m, ...): self` named-arguments factory. They carry primitives and a
  resolved `imageUrl`/public URL — never the Eloquent model.
- **Controllers** are thin: resolve Actions + the module's Manager contract via the
  constructor, delegate to the Action, and return an API Resource wrapped in
  `response()->json(new XResource($dto), 201)`. They use the `AuthorizesRequests` trait
  for `$this->authorize(...)` on `destroy`/`showAdmin`.
- **Form Requests** own validation **and** authorization for store/update.
  `authorize()` returns a **permission** check —
  `(bool) $this->user()?->can('catalog.product.create')` — so unauthorized users get
  **403 before validation** (never a 422 bleed-through).
- **API Resources** accept **DTOs**, never Eloquent models.
- **Authorization is permission-based, not role-based.** Policies delegate to
  `$user->can('module.entity.action')`. Any user granted a permission can act,
  independent of role. Roles (`admin`, `customer`) are just permission bundles seeded by
  the module seeders; `admin` receives all permissions.
- **Routes:** public read endpoints carry no auth; write + admin-read endpoints sit inside
  a `Route::middleware('auth:sanctum')` group. `auth:sanctum` yields **401** for
  unauthenticated; policies yield **403** for unauthorized; public routes never return
  401/403.
- **Rate limiting (always apply):** Every route group must carry a named throttle middleware.
  Five named limiters are defined in `AppServiceProvider::configureRateLimiting()`:
  `otp` (5/min per IP — OTP endpoints only), `public` (120/min per IP — open reads),
  `inventory-batch` (30/min per IP — unauthenticated batch), `uploads` (20/min per user —
  file upload), `api` (60/min per user, 30/min per IP fallback — all authenticated routes
  and guest cart). Two specialised limiters sit on top of `api` for specific routes:
  `delivery-confirm` (per caller + shipment) and `blog-comments` (per user — Blog comment/reply/report,
  `BLOG_COMMENT_RATE_LIMIT`, default 10/min). When adding a new module, choose the appropriate limiter and apply it at
  the route-group level. Exceeding the limit returns **429** with a `Retry-After` header.
- **Pagination:** list endpoints return a `LengthAwarePaginator` (`{data, links, meta}`
  envelope), default 15/page, `per_page` clamped 1–100, `page` for the page number — both
  auto-documented by Scramble.
- **Config over constants:** tunables live in `config/*.php` (e.g.
  `config/identity.php` → `otp.length`, `otp.ttl_minutes`) backed by `.env` keys.
- **Code style:** Laravel Pint is installed (dev) alongside `.editorconfig` and
  `.styleci.yml`. Run Pint before finishing edits.

---

## 5. Module ledger (current state)

> Always re-check section 3 of `AGENT_CONTEXT.md` — it is the live ledger.

Order customer detail is available at `GET /api/v1/orders/{publicCode}`: authenticated ownership is enforced in the exact Order query, and the endpoint-specific aggregate returns the existing Order/items plus all customer-safe Payment attempts and the full live Shipment/history without changing existing endpoints.

Order items snapshot prices and images at checkout and are never refreshed or backfilled from Catalog: `regular_price_per_unit` is Catalog's `base_price`, `automatic_discount_amount_per_unit` + `automatic_discount_snapshot` record the winning Promotion rule, `price_per_unit` is the effective price actually charged (before any order-level coupon) and `line_total` follows it. `product_snapshot.image_url` is the variant image and `product_snapshot.primary_image_url` the parent product primary image. Legacy `compare_at_price` is retained for pre-Promotion orders and is always `null` on new ones.

| Module | Status | Notes |
|---|---|---|
| **Identity** | ✅ Complete | OTP + password auth (split-auth onboarding), profiles, RBAC (`customer`/`admin`/`delivery`), admin user creation, provinces/cities, addresses |
| **Media** | ✅ Complete | File upload ledger + standalone upload/delete endpoints |
| **Catalog** | ✅ Complete | Categories, products, galleries, variants, atomic nested create, variant upsert on update, variant `type` (`image`/`color`), admin all-status product index — 128 tests |
| **Inventory** | ✅ Complete | Stock tracking, reservation lifecycle, append-only ledger — 24 tests |
| **Cart** | ✅ Complete | Guest + auth carts, stock-validated add/update, Catalog price enrichment — 15 tests |
| **Order** | ✅ Implemented | `Modules/Order/` (singular). Provider registered in `bootstrap/providers.php`. Checkout from cart → order (`POST /api/v1/orders`), paginated my-orders (`GET /api/v1/orders`), owner-only cancel (`POST /api/v1/orders/{order}/cancel` → releases reserved stock), status lifecycle (pending/paid/processing/shipped/cancelled/failed), `orders:cancel-expired` + hourly `orders:sync-sales-counts` commands. Tests under `tests/Feature/Order/`. |
| **Payment** | ✅ Implemented | `Modules/Payment/`. Provider registered. `POST /api/v1/payments/initialize` (online → Zarinpal `redirect_url`; in_person → `pending_cash` + marks order paid; **403 unless the order belongs to the caller**) and public `GET /api/v1/payments/zarinpal/callback` (verify/capture — stays on the backend domain; after verification it **renders the Blade page `payment::result`** instead of JSON, with buttons pointing at `config('frontend.url')`). **Payment amounts inside the application are tomans; Zarinpal accepts rials, so both initialize and verify requests must send `amount * 10` (application tomans → external rials).** Tests under `tests/Feature/Payment/`. |
| **Shipment** | ✅ Implemented | `Modules/Shipment/`. Provider registered. Methods are code/config (no `shipment_methods` table): **21 Iran Post 1405 postal methods** (per-method `SHIPPING_ENABLE_POST_*` toggles, fail-closed pricing with an itemised `price_breakdown`, 10 % postal tax + 50,000-toman packaging — see "Shipment — key facts") plus `local_delivery`/`in_person_pickup`; `post_standard`/`post_express` are retired (history only), except that `post_standard` is the fixed-price Normal Post fallback offered only to carts with a missing item weight. Checkout uses `shipment_method_code` (Order stores an immutable `shipment_snapshot`; legacy `shipment_method_id` kept nullable for BC). Local-delivery cinema-session slots (`shipment:generate-delivery-slots`, scheduled daily) with capacity/reservations; held on pending order, confirmed on paid, released on cancel/expire. Operational `shipments` record created **only when the order becomes paid** (idempotent by `order_id`, at the shared `markAsPaid` path, which also commits inventory once). Method-specific status workflows (postal ends at `handed_to_post` → order `shipped`; local `delivered`/pickup `picked_up` → order `completed`). Delivery-worker assignment + customer handoff codes for local delivery (see key facts). Customer read, delivery-worker, and admin/operator endpoints under `/api/v1/shipment*`, `/api/v1/shipments/*`, `/api/v1/delivery/shipments*`, `/api/v1/admin/shipments*`. Tests under `tests/Feature/Shipment/` + `tests/Unit/Shipment/`. |

| **Promotion** | ✅ Implemented | `Modules/Promotion/`. Provider registered **before Catalog** (Catalog resolves it for live pricing). Owns discounts, discount targets, coupons, coupon redemptions, campaigns. Automatic discounts (one winner per variant, never stacked) + order-level coupons (one per order, stacked after automatics). Admin API under `/api/v1/admin/promotions/*`; **no customer-facing routes of its own**. Tests under `tests/Feature/Promotion/` + `tests/Unit/Promotion/`. Full explainer: `DISCOUNT_ARCHITECTURE.html`. |
| **Notification** | ✅ Infrastructure | `Modules/Notification/`. Provider registered. In-app notification storage (`notifications`) + external-delivery audit (`notification_deliveries`), `NotificationManagerInterface` (`send`/`getUserNotifications`/`markAsRead`/`unreadCount`), channel abstraction (`DatabaseChannel`, `SmsChannel` — no email/push). **SMS is optional:** internal template names are the `NotificationTemplate` enum; when the active provider has no template id configured for one, the send is *skipped* (info log + `skipped` delivery row), never thrown and never failed — `DeliveryStatus` is pending/sent/failed/skipped. Customer API: `GET /api/v1/notifications`, `POST /api/v1/notifications/{id}/read` (owner-only, 403 otherwise). Admin API: `GET`/`PUT /api/v1/admin/notifications/admin-order-paid-sms-recipients` (`notification.admin-sms-recipients.manage`) — **every** admin gets the in-app `admin_order_paid` notification, but only the admins selected here also get the `admin_order_paid` SMS. Selection lives in Notification's own generic `notification_recipient_preferences` table (user + notification type + channel); `user_id` is a loose Identity reference and admin-ness is checked through `IdentityManagerInterface::isAdmin()`, never an FK or `exists:users,id`. **Business flows are wired via published integration events** (primitives only, `Domain/Events/`): `OrderPaidEvent` (from `markAsPaid`, real transition only → customer db+sms + admin db, selected admins also sms), `PaymentFailedEvent` (verification-failure branch → customer db), `OrderCancelledEvent` (customer/admin cancel actions → db+sms), `Shipment{PreparingStarted,ReadyForPickup,HandedToPost,OutForDelivery,Delivered}Event` (from `ShipmentTransitionService`). The generic `ShipmentSentEvent` is gone; `NotificationType::SHIPMENT_SENT` stays defined for historical rows only and is never emitted. Listeners live in `Notification/Application/Listeners`, are registered in `NotificationServiceProvider::boot()`, and all implement `ShouldHandleEventsAfterCommit`. Never call `NotificationManagerInterface` from a controller, callback, or resource. Tests under `tests/Feature/Notification/`. |
| **Sms** | ✅ Infrastructure | `Modules/Sms/`. Provider registered. `SmsManagerInterface` → `SmsProviderFactory` → `SmsProviderInterface` (`smsir`/`log`/`fake`), config-backed via `config/sms.php` + `SMS_*` env. Stable internal `SmsMessageDTO` (receiver/template/parameters); providers own all API-shape translation. `SmsResultDTO` has three outcomes — success / **skipped** (provider not configured for that template; expected) / failure (a real attempt that failed). **Separate from Identity's `OtpSenderInterface`** — never reuse it. Tests under `tests/Feature/Sms/`. |
| **Analytics** | ✅ Implemented | `Modules/Analytics/`. Provider registered. Read-model and reporting authority. Never queries other modules' tables or imports other modules' Eloquent models. Consumes published integration domain events carrying immutable `$eventId` UUIDs (`OrderPaidEvent`, `OrderCancelledEvent`, `PaymentSuccessfulEvent`, `PaymentFailedEvent`, `PaymentCancelledEvent`, `Shipment{AssignedToDelivery,HandedToPost,Delivered,DeliveryFailed}Event`). Event processing is atomic and idempotent via `analytics_processed_events` deduplication. Owns 10 reporting tables + 1 category index + 1 processed events table: `analytics_daily_sales`, `analytics_product_sales`, `analytics_variant_sales`, `analytics_category_sales` (hierarchical propagation: item category + all ancestor categories are updated on purchase), `analytics_customer_stats`, `analytics_payment_stats`, `analytics_delivery_stats` (stores additive `total_delivery_minutes` to calculate accurate weighted averages), `analytics_driver_stats` (`total_delivery_minutes`), `analytics_discount_usage`, `analytics_coupon_usage`, `analytics_product_categories` (event-maintained self-contained index enabling category-filtered product reporting without Catalog cross-module queries), `analytics_processed_events`. Admin APIs (`analytics.view` permission): `GET /api/v1/admin/analytics/dashboard`, `GET /api/v1/admin/analytics/sales`, `GET /api/v1/admin/analytics/products`, `GET /api/v1/admin/analytics/customers`, `GET /api/v1/admin/analytics/delivery`. Tests under `tests/Feature/Analytics/`. |
| **Review** | ✅ Implemented | `Modules/Review/`. Provider registered. One entity — `Review` — is both star rating and comment (no separate Comment entity; product subjects only today, blog-ready via the enum-backed `subject_type`). Loose subject reference (no FK, no morph map); verified-purchase gating resolved server-side through the new `OrderManagerInterface::hasPurchasedProduct()` and enforced by validation (non-purchasers may comment but sending a rating/photos is 422). One review per `(user_id, subject_type, subject_id)` unique index — POST upgrades in place (201 create / 200 upgrade) and every edit re-resolves purchase status and resets `status=pending`. Hourly `reviews:sync-product-ratings` pushes approved+rated-only tallies through the new `CatalogManagerInterface::syncRatingSummary()`; Catalog stores raw `products.rating_sum`/`rating_count`, derives `rating_average`, adds `sort=rating` + `min_rating`. Customer routes under `/api/v1/reviews*`, admin under `/api/v1/admin/reviews*`. Tests under `tests/Feature/Review/`. |
| **Wishlist** | ✅ Implemented | `Modules/Wishlist/` (**leaf** — imports no other module; deals only in primitives). Provider registered **before Catalog**. Owns `product_likes` (`unique(user_id, product_id)`) and `availability_subscriptions` (`unique(user_id, sku)`, one-shot `notified_at`) with loose refs (no FKs). `WishlistManagerInterface` is the only entry point. **Catalog owns the HTTP surface** (`Catalog → Wishlist`): `POST`/`DELETE /api/v1/catalog/products/{uuid}/like` → `{liked}`, `GET /api/v1/catalog/liked-products` (paginated `ProductResource`), `POST`/`DELETE /api/v1/catalog/variants/sku/{sku}/availability-notification` → `{availability_notification_requested}` — all `auth:sanctum`, self-service, caller-scoped (no `user_id` from client), no permission. `ProductResource.is_liked` + `ProductVariantResource.availability_notification_requested` are batched per page (no N+1, `false` for guests). **Restock is event-driven, never polled:** Inventory publishes `InventoryRestockedEvent` (primitives) when available stock crosses `<=0 → >0` (in `adjustStock`/`releaseReservation`); Notification's `SendProductAvailableNotifications` (`ShouldHandleEventsAfterCommit`) claims subscribers atomically (one-shot, dedup-by-consumption), resolves name/code via `CatalogManagerInterface::findVariantBySku()`, and sends db + best-effort sms (`NotificationType`/`NotificationTemplate::PRODUCT_AVAILABLE`). Tests under `tests/Feature/Wishlist/` + `tests/Feature/Inventory/RestockEventTest`. |
| **Ticket** | ✅ Implemented | `Modules/Ticket/`. Provider registered (last). Customer support tickets: `tickets` (public code `bdk-XXXXXX` in `ticket_number`), `ticket_messages` (types `customer_reply`/`admin_reply`/`internal_note`/`system_message` — **internal notes are filtered out of every customer response at the query layer**; optional **attachments** as `media_ids` JSON — pre-uploaded Media referenced by id, loose coupling like `reviews.gallery_media_ids`, validated to be **owned by the caller** via `MediaManagerInterface::ownedByUser()` so nobody can attach another user's media, rendered through the existing `MediaResource`, and hidden from customers on internal notes because the whole message is), `ticket_references` (loose enum-typed pointers — `order`/`payment`/`shipment`/`product`/`variant` + the quoted public code; **no FK, never resolved for display**, but **ownership-gated at creation**: Ticket publishes `TicketReferenceValidatorInterface` and each owning module registers a validator under the `ticket.reference_validators` container tag that answers "does this code belong to the caller?" from its own tables — a customer cannot attach another user's `order`/`payment`/`shipment` code (422); `product`/`variant` are public and need no validator), `ticket_categories` (admin-managed; tickets store the immutable `code`). Enums `TicketStatus`/`TicketPriority`/`TicketMessageType`/`TicketReferenceType`. **New `support` Spatie role** (created in `TicketPermissionsSeeder`, additive like `delivery` — never `syncRoles`). Customer routes `/api/v1/tickets*` + `/api/v1/ticket-categories`; support routes `/api/v1/support/tickets*` (**assignee-scoped: a non-assignee gets 404, never 403** — structural scoping like the delivery driver); admin routes `/api/v1/admin/tickets*`, `/api/v1/admin/ticket-categories*`, `/api/v1/admin/support-users`, `POST`/`DELETE /api/v1/admin/users/{id}/roles/support`. Identity extended with `isSupportUser`/`getSupportUserIds`/`getSupportUserSummaries`/`grantSupportRole`/`revokeSupportRole` (Ticket imports **no** User model — assignment validity is `IdentityManagerInterface::isSupportUser()`). Notifications via primitives-only integration events (`TicketCreated`/`TicketReplyCreated`/`TicketAssigned`/`TicketStatusChanged`, dispatched inside the write transaction) → listeners in the Notification module (`NotificationType`/`NotificationTemplate::TICKET_*`, SMS best-effort/skipped). Tests under `tests/Feature/Ticket/`. |
| **ProductReviewAI** | ✅ Implemented | `Modules/ProductReviewAI/`. Provider registered **after Catalog + Review** (it consumes both contracts). Admin-only AI drafting of Persian, customer-style product reviews from real marketplace reviews, then an approval workflow; approved drafts publish as **ordinary product reviews** via `ReviewManagerInterface::createAiReview()` (no separate storefront section) with full backend provenance. **Adapter architecture** for external sources (`ReviewSourceInterface` + `DigikalaSource`, resolved by driver code via `ReviewSourceFactory` — never `if source == digikala`) and a **replaceable AI provider** (`AIProviderInterface` + `AvalAIProvider`, OpenAI-compatible, default model `deepseek-v4.1-flash`, via `AIProviderFactory`). **Real integrations only, fail-loud:** missing config (e.g. `AVALAI_API_KEY`, Digikala base URL) never falls back to fake data — the run is marked `failed` with a reason and logged. Two-stage AI (analysis → generation) runs in the queued `GenerateProductAIReviewsJob` (scraping + AI never in the HTTP request). 8 tables (`review_sources`, `external_product_mappings`, `external_reviews`, `ai_prompts` (versioned), `ai_review_generations`, `ai_generated_reviews`, `ai_generated_review_versions`, `ai_review_generation_logs`). Permission `product-review-ai.manage` (admin only). Admin API under `/api/v1/admin/products/{product}/ai-reviews/*` (search, mappings, generate, regenerate, generations), `/api/v1/admin/ai-reviews/{id}*` (show generation, edit/approve/reject draft), and read-only `/api/v1/admin/ai-prompts*`. **You never send a prompt name** — prompts are auto-resolved server-side; the prompt endpoints are for browsing only. Every external/AI call logs its URL + response (app log + generation ledger). **Generation monitoring/recovery** under `/api/v1/admin/ai-reviews/generations*` (global list, stats, status, sanitized logs, retry) with atomic claim, explicit stages, structured `failure_code`s, immutable `request_context` snapshot, and the `ai-reviews:detect-stuck-generations` command (every 5 min) — see "ProductReviewAI — generation monitoring". Tests under `tests/Feature/ProductReviewAI/`. |
| **Blog** | ✅ Implemented | `Modules/Blog/`. Provider registered last. Editorial Blog/CMS: posts (`bdb-XXXXXX`, HTML-only content **sanitized server-side** via `BlogHtmlSanitizerInterface` → `symfony/html-sanitizer`), workflow draft→in_review→approved→scheduled/published→archived with idempotent publish + `blogs:publish-scheduled` (every minute, also handles `unpublish_at`), optimistic locking (`version`, **409**), append-only revisions (restore = new revision), autosave, audit trail, private editorial notes, slug history with redirects, SEO + JSON-LD, hierarchical categories, flat tags, Blog-owned authors (loose Identity `user_id`), shoppable articles (loose `product_id`, hydrated live via Catalog), threaded comments (`bdm-XXXXXX`, **not** the Review module) with moderation/reports/reactions, likes, bookmarks, follow-subscriptions, collections, keyed placements, RSS feed, sitemap, signed previews. Depends only on Media/Catalog/Identity contracts; Catalog never depends on Blog. Publishes `BlogManagerInterface` + primitives-only events consumed by Notification (in-app) and Analytics (`analytics_blog_daily_stats`). Public `/api/v1/blog/*` (`throttle:public`), self-service `/api/v1/blog/*` (`auth:sanctum` + `throttle:api`, `blog-comments` limiter), admin `/api/v1/admin/blog/*`. Granular `blog.*` permissions. Tests under `tests/Feature/Blog/` (119). |

**Test suite baseline (after the Normal Post missing-weight fallback, 2026-11-22): 1242 tests (1239 green).** The 3 failures are
pre-existing and fail identically on a clean tree — do not "fix" them as part of unrelated work:
`ProfileTest::authenticated_user_can_update_profile`, `Payment\PaymentTest::callback_page_links_use_configured_frontend_url_and_real_order` (callback URL now uses the order public code; that assertion still expects the numeric id), `Analytics\FinancialAnalyticsSafetyTest::payment_failed_and_cancelled_events_do_not_mutate_sales_tables`.
(The former Shipment `PostTariffSeeder` failures were fixed by the seeder rename.) `Promotion\CartAndOrderPricingTest`
hits the live Zarinpal sandbox and can flake on network timeouts.

### Delivery workers — cross-module rule
- **A delivery worker is a shopper who also delivers: they hold `customer` *and* `delivery`.** The `delivery` role carries only
  `shipment.delivery.view-assigned` + `shipment.delivery.complete-assigned` and never duplicates the customer bundle. Adding or
  removing it is additive — never `syncRoles`. There is no `user` role; the shopper role is `customer`.
- **Admin surface:** `POST /api/v1/admin/users` (create a `customer` or `delivery` account — never an `admin`, never a password;
  `profile.create-any`, **plus** `profile.assign-delivery` for `role=delivery`), `POST /api/v1/admin/users/{user}/delivery-role`
  (idempotent, phone required, `profile.assign-delivery`), `GET /api/v1/admin/users?role=delivery`.
- **Shipment asks Identity, never the User model:** `IdentityManagerInterface::isDeliveryUser()`, `getDeliveryUserIds()`, and
  `getOwnedAddressSnapshot()` (→ `AddressSnapshotDTO`, which now carries `latitude`/`longitude`/`map_address` into the frozen
  shipment address snapshot).
- **Assignment belongs to the shipment, never the order,** and only to `local_delivery`. `POST /admin/shipments/{code}/assign-delivery`
  (`shipment.delivery.assign`). Reassignment closes the open `shipment_delivery_assignments` row and opens a new one in one
  transaction; assigning the current assignee is idempotent and notifies nobody.
- **A local delivery cannot enter `out_for_delivery` without an assignee** (422 on `assigned_delivery_user_id`), enforced in
  `ShipmentTransitionService` so both the first dispatch and the `delivery_failed` retry are covered. Admin still owns dispatch.
- **Dispatch mints a CSPRNG customer handoff code; only the hash is stored.** Never persist or expose the plaintext — not in the
  shipment, history, stored notifications, logs, or any API response. It rides on `ShipmentOutForDeliveryEvent` as a transient
  `deliveryCode` so local delivery still sends exactly **one** customer SMS (`shipment_out_for_delivery`).
- **A code is valid only for its attempt.** `delivery_failed` clears the hash; the next dispatch mints a new one; `delivered` consumes
  it. Reassignment mid-delivery does not regenerate it.
- **Completion needs the code from everyone.** Driver and admin routes share `MarkShipmentDeliveredAction`; only assignment
  authorization differs. There is no admin bypass. Non-assignee drivers get **404**, not 403 — the driver API is scoped structurally,
  never fetched-then-403'd.
- **Resend mints a new code (there is no old plaintext to recover), is SMS-only, and raises no second in-app notification.**
  Guessing is bounded by the `delivery-confirm` limiter, keyed by caller **and** shipment.

### Shipment — key facts
- **Methods are code + configuration, never a DB table.** `ShipmentMethodRegistry` merges the 21 Iran Post 1405 postal methods (`Post1405Catalog` + per-method `SHIPPING_ENABLE_POST_*` toggles) with `config('shipment.methods')` (`local_delivery`, `in_person_pickup`, and the **retired** `post_standard`/`post_express`, readable for history only and never selectable through `find()` — `post_standard` is reachable only as the missing-weight Normal Post fallback below). Methods are keyed by stable **code**; non-postal prices are integer tomans; pickup is free/address-less; postal methods have **no** static price. Adapt via config/env only.
- **Order owns the money + immutable snapshot; Shipment owns fulfillment.** Checkout (`POST /api/v1/orders`) accepts `shipment_method_code`, `address_id?`, `delivery_slot_id?`, `notes?`. `OrderController` calls `ShipmentManagerInterface::validateSelection()` (422 with field errors on bad address/eligibility/slot), then `CreateOrderAction` snapshots the selection, reserves inventory, and (local delivery only) holds the slot under `lockForUpdate()`.
- **Shipment activates at the shared paid path.** `EloquentOrderManager::markAsPaid()` is row-locked + idempotent: it commits the inventory reservation exactly once and calls `ShipmentManagerInterface::activateForPaidOrder()` (idempotent by unique `shipments.order_id`, confirms the held slot). Never tie activation to the Zarinpal callback alone — in-person payment also pays the order.
- **Postal tracking ends at `handed_to_post`.** Do not add/expose `in_transit`/carrier `out_for_delivery`/`delivered` for postal shipments. `ShipmentStatus::toOrderStatus()` maps detailed status → order summary (`handed_to_post`/`out_for_delivery` → `shipped`; `delivered`/`picked_up` → `completed`).
- **Slots are the source of truth for capacity** (no `reserved_count`). remaining = capacity − admin_reserved − active(held+confirmed). Generate with `shipment:generate-delivery-slots` (idempotent; never overwrites operator edits / reopens closed slots).
- **Customer Shipment discovery is explicit.** `GET /shipment/methods` without `address_id` returns only canonical configured methods with `requires_address:false` (currently pickup); valid owned addresses run normal eligibility, while explicit invalid/foreign ids remain 422 and checkout validation stays strict. `GET /shipment/delivery-slots` whitelists `date`/`starts_at`/`remaining_capacity`/`capacity`/`created_at` with `asc`/`desc`, defaulting to `date ASC, starts_at ASC`; remaining-capacity sorting reuses the reservation-aware calculation.
- **Contracts only across the wall.** Shipment imports no Order/Identity/Media models; Order/Payment reach Shipment solely through `ShipmentManagerInterface` + DTOs. `LocalDeliveryEligibilityInterface` isolates the supported-region rule.
- **Iran Post 1405 postal pricing is the Shipment module's job — never Order/Cart.** Full write-up: `POST_1405_SHIPPING.md`. Local delivery and pickup keep their static `config('shipment.methods.*.price')` (no packaging, no postal tax).
  - **One pricing path.** `getAvailableMethods(userId, addressId, ShipmentParcelDTO)` (method list) and `quoteSelection(ShipmentSelectionDTO, ShipmentParcelDTO): ShippingQuoteDTO` (checkout) both go through `EloquentShipmentManager::quotePostal()` → `PostShippingCalculator` (bound to `ShippingCostCalculatorInterface`). Callers pass primitives only (sku, quantity, unit weight). `CreateOrderAction` writes `quote.total` to `orders.shipping_cost` and merges `quote.toSnapshot()` (`price_breakdown`, `tariff_year`, `rate_zone`, `weight_grams`) into `shipment_snapshot`; `activateForPaidOrder()` copies cost + breakdown to the shipment and **never recalculates**.
  - **Fail-closed — never a fallback for tariff/route/address problems.** Unpriceable ⇒ `PostalServiceUnavailableException(PostalUnavailableReason)` ⇒ `available:false, price:null, unavailable_code` in the list, **422** at checkout. Missing/≤0 variant weight is never counted as 0. Missing origin/destination province or city ⇒ unavailable (never "non_neighbor"). A toggle `true` only permits evaluation; D+1/D+2/same-day/urban need explicit coverage allow-lists **unless** `SHIPPING_POST_ALLOW_UNVERIFIED_ROUTES=true` (open-route mode, default `false`, production `true`): a shop-side offer policy — **not** carrier confirmation — that bypasses only the allow-lists, never the urban-same-city / intercity-different-city split, the urban rate zone (Qom 599 = `province_center`), weight/carton/tariff rules or the missing-weight fallback. 1405 methods are evaluated independently of the local-delivery area (urban post may sit beside local delivery in Qom city); only `post_standard` keeps the inside-the-area exclusion.
  - **The one fallback: Normal Post (پست عادی) for a missing weight.** If any cart item has a missing/≤0 weight and `MissingWeightFallbackPolicy` is enabled (`SHIPPING_MISSING_WEIGHT_FALLBACK_ENABLED`, `SHIPMENT_POST_STANDARD_PRICE` = integer **tomans**, final charge — no tariff/surcharge/postal tax/packaging), the cart gets exactly one postal option, `post_standard` (`pricing_mode=fixed_missing_weight_fallback`), and every 1405 method is `weight_missing`. `post_standard` stays `retired` in the registry; `validateSelection()` admits it only while the fallback is enabled and `quoteSelection()` decides from the re-read parcel (all weights valid ⇒ 422 `fallback_not_applicable`; a 1405 method with a missing weight ⇒ 422 `shipment_method_code`). Fallback disabled ⇒ the old `items.{sku}.weight_grams` 422. Never price from the subset of items that have a weight, and never extend the fallback to tariff/route/address failures.
  - **Formula (integer tomans, each % floored):** base + started-kg extra → 20 % Tehran/Alborz (provinces 8, 5) **xor** 15 % metropolitan (cities 347,115,530,9,599,382,703) → 5 % large province (21,16,17,10,11,4,15,31 — not Khuzestan 13) → island 25,500/started kg (explicit lists only) → fragile 25 % → electronic 7,700 (registered non-priority) → compensation (off) → **postal tax 10 % of configured components** → **packaging 50,000 once, untaxed**. Percentages are `shipping_parameters` rows; a missing row withholds the quote. Every % is on the postal service charge — never on the island fee, packaging, or each other.
  - **Postal tax is inside `shipping_cost`.** `orders.tax_amount` is product tax (still 0) — never add postal tax there too.
  - **Tariffs are data.** `postal_services_1405` + `postal_tariffs_1405` (closed gram brackets, `extra_above_grams` thresholds), seeded insert-if-missing by `PostalService1405Seeder`/`PostalTariff1405Seeder` from `Post1405Catalog` — operator edits are kept and reported, never overwritten. Legacy `post_tariffs` is untouched; `PostTariffSeeder` is a no-op. Run `php artisan shipping:post-1405:verify` after deploys.
  - **Distance is DB-driven, owned by Identity.** `province_neighbors` + `getProvinceDistanceType()` (`same_province`/`neighbor`/`non_neighbor`); urban rate zones come only from `SHIPPING_POST_URBAN_*_CITY_IDS`. Shipment never queries provinces/cities directly (`getLocationReferences()` for verification).
  - **Weight** lives on Catalog's nullable `product_variants.weight_grams` (whole grams).

### Promotion — key facts
- **Promotion is a leaf.** It imports no Catalog/Cart/Order/Payment model, contract, or DTO. Everything arrives as
  primitives or Promotion DTOs. The arrow is `Cart → Catalog → Promotion`, `Order → Catalog`, `Order → Promotion`,
  `Payment → Order`. Two consequences that look like bugs but are deliberate: **discount targets are never validated
  against Catalog** (a target naming a deleted product is simply inert), and **category ancestry is resolved by
  Catalog**, which passes the full ancestor chain in the pricing context.
- **Catalog owns only `base_price`.** `product_variants.compare_at_price` is dropped; sending it is ignored.
  `order_items.compare_at_price` is legacy historical data — kept, still rendered, always `null` on new orders, never
  backfilled.
- **Automatic discounts never stack.** Every matching rule is costed in tomans; the largest reduction wins. Specificity
  does **not** override savings (30% product beats 20% variant). Exact ties break by: most specific matched target
  (variant → product → category → brand) → higher `priority` → lowest discount id.
- **Integer basis points only** (`2000` = 20%, `1250` = 12.5%, `10000` = 100%). `DiscountCalculator` multiplies before
  dividing, floors consistently, and clamps to `[0, amount]`. No float touches a price.
- **Two legal discount shapes.** `automatic` ⇒ `scope=targeted` + ≥1 target + no `min_subtotal`; `coupon` ⇒ `scope=all`
  + zero targets. `scope=all` is **not** a store-wide sale — the rule is dormant until a code activates it on an order.
  Store-wide *automatic* discounts are not supported.
- **Batch or nothing.** `evaluateAutomaticDiscounts()` is batch-only. `EloquentCatalogManager` prices a whole page in one
  call beside the existing media/stock batching; a test asserts a 10-product page costs no more queries than a 1-product page.
- **`has_discount` is a SQL constraint**, built from `getActiveAutomaticTargetDefinitions()` and Catalog's own tables, so
  pagination counts stay correct. It carries explicit `IS NOT NULL` guards (`NULL IN (…)` is `NULL`, which would drop
  uncategorized/brandless products from a `has_discount=false` page). `min_price`/`max_price`/`sort=cheapest`/
  `sort=most_expensive` keep their **base_price** semantics.
- **Cart never calls Promotion** — it reads Catalog, which already applied the winner. Cart stores nothing promotional
  and **no coupon state**; coupons attach to an order, not a cart.
- **One coupon per order, stacked after automatics**, calculated on the post-automatic merchandise subtotal only —
  shipping and tax are excluded from both `min_subtotal` and the amount. **Never allocated across items.**
- **Order, not Payment, owns coupon money.** `OrderManagerInterface::finalizeForPayment()` validates, reserves, recomputes
  the total, and stamps `payment_pricing_finalized_at`. The **first** attempt freezes the coupon/no-coupon decision;
  retrying with the same code (any case) or omitting it is allowed, a different code is 422. Payment charges the frozen
  `order.total_amount` and accepts only `coupon_code` — never an amount or percentage. A gateway failure leaves the
  freeze and reservation intact.
- **Reservation is row-locked before counting** (`lockForUpdate()` on the coupon), with unique `coupon_redemptions.order_id`
  as backstop and one-coupon-per-order enforcement. Limits count `reserved + redeemed`, never `released`.
- **Lifecycle reuses the shared primitives:** release in `CancelOrderAction::releaseAndCancel()` (customer cancel, admin
  cancel, TTL expiry, pending-order replacement), redemption in `EloquentOrderManager::markAsPaid()` (online capture and
  in-person cash). Both idempotent. A **failed payment does not release** — the order is still payable.
- **Campaigns are merchandising, not pricing.** One campaign links many different automatic rules, so its products can
  each carry a different discount; it never forces its own rule to win. Only automatic rules may be linked. Storefront
  endpoints live in **Catalog** (`GET /catalog/campaigns`, `/{slug}`, `/{slug}/products`) because resolving products
  needs Catalog's tables — Promotion publishes only metadata and raw target ids.
- Permissions: `promotion.{view-admin,create,update,delete}`, `promotion.coupon.manage`, `promotion.campaign.manage` —
  all seeded to `admin`, none to `customer`. Customer-facing promotion surfaces need **no** promotion permission.
- Deletes are soft-deletes; redemption history and order snapshots are never destroyed.

### Identity — key facts
- **OTP + password split-auth, phone-based, unified register+login** (sign-up == login).
  `POST /api/v1/auth/check-user` (`phone_number`) returns `is_new_user` + `allowed_methods`:
  unknown phones get `["otp"]` (verify ownership first), known phones get `["password", "otp"]`.
  `POST /api/v1/otp/request` (`phone` `09xxxxxxxxx`, optional `name`/`last_name`) finds-or-creates
  the user (assigns `customer` on first contact, persisting any supplied names) and sends a
  hashed, short-TTL numeric code.
  `POST /api/v1/otp/verify` (`phone`, `code`, `device_name`) consumes the single-use code and
  mints a Sanctum token — it only proves phone ownership and no longer accepts `name`/`password`.
- **Set password:** `POST /api/v1/auth/set-password` (`password`, 8–255, `confirmed` +
  `password_confirmation`) is **authenticated** (`auth:sanctum`) — an existing user adds or replaces
  their own password (hashed via `Hash::make`); the token proves ownership, so no current password
  is required. Guests get **401**; mismatched confirmation → **422**.
- **Password login:** `POST /api/v1/auth/login-password` (`phone_number`, `password`,
  optional `device_name`) verifies via `Hash::check` and mints a token. Unknown phone / wrong
  password / password-less account all return a generic **401 `Invalid credentials.`**
  Passwords are hashed (`Hash::make`); `password` is nullable so accounts may stay OTP-only.
  `throttle:otp` guards the route; `check-user` uses `throttle:public`.
- **Profile:** `User` has a nullable `last_name` alongside `name`; both are settable at OTP
  registration and via `PATCH /api/v1/profile` (and admin user update), and appear on
  `UserResource`/`AuthUserResource`.
- OTP is stored **hashed** (`otp_code`, hidden) with `otp_expires_at`; verified via
  `Hash::check`, consumed on success (replay-safe).
- **Delivery boundary:** `OtpSenderInterface::send(phone, code)`. In production, bound to
  `SmsIrOtpSender` (calls `POST https://api.sms.ir/v1/send/verify`, template-based only,
  converts `09XXXXXXXXX` → `98XXXXXXXXX`). Falls back to `LogOtpSender` when
  `SMSIR_API_KEY` is empty — no code changes needed between environments. Config lives in
  `config/identity.php` under the `sms` key (`api_key`, `template_id`, `code_param`).
- **Public contract:** `IdentityManagerInterface::isAdmin(int $userId): bool` — but prefer
  direct `$user->can('...')` permission checks in policies over role checks.
- **Province adjacency ("shipping location matrices").** `province_neighbors` table + `ProvinceNeighbor` model live
  here (Identity owns provinces/cities). `IdentityManagerInterface::getProvinceDistanceType(?origin, ?dest)` returns
  `same_province`/`neighbor`/`non_neighbor` (adjacency matched either direction; null → `non_neighbor`) — the Shipment
  Post calculator asks this instead of joining across the wall. Seeded idempotently **by province name** via
  `ProvinceNeighborSeeder` (wired into `IdentityModuleSeeder` after `LocationSeeder`).

### Media — key facts
- **Only entry point:** `MediaManagerInterface` —
  `upload(UploadedFile, string $folder): MediaDTO`, `getMedia`, `getMediaCollection`,
  `delete`. No other module performs raw file I/O.
- `MediaDTO` carries the public URL via `Storage::url()`.
- **One usage flow:** pre-upload (`POST /api/v1/media` → get `media_id` → pass `primary_media_id` / `gallery_media_ids` / `variants.*.media_id` to a Catalog write endpoint). Catalog product endpoints no longer accept inline file uploads directly.
- **Ownership:** `media.uploaded_by_user_id` (nullable loose Identity ref, recorded from `auth()->id()` on upload) tracks the uploader. `MediaManagerInterface::ownedByUser(array $ids, int $userId): bool` (all ids must exist **and** belong to the user) is the boundary a consumer uses to reject attaching someone else's media — never a direct media-table query. Uploading still requires the `media.upload` permission (admin by role; grant per-user/role to let customers or support upload, e.g. ticket attachments).

### Catalog — key facts
- **Product public identifier is a public code (stored in the `uuid` column).** `Product` carries a unique,
  server-generated `bdp-XXXXXX` code in the `uuid` column — **not** a v4 UUID (the column name is historical).
  Generated via `Product::generateUniquePublicCode()`; `generateUniqueUuid()` remains as a compatibility
  wrapper. Never accepted from client input. It is the API-facing handle: all product-level routes are
  `{uuid}`, constrained by `PublicCodeGenerator::routePattern(PublicCodeEntity::Product, '[0-9a-fA-F\-]+')`
  so **both** the new code and pre-existing 7-char hex codes (e.g. `a3f9c1b`) resolve while reserved segments
  like `admin`/`slug` stay excluded. Existing values were never rewritten. The `uuid` column is `string(16)`
  (not the native `uuid`/`char(36)` type, so short codes are valid on Postgres). Because seeders run under
  `WithoutModelEvents` (which mutes the `creating` hook) *and* `uuid` is not mass-assignable, the product
  seeder builds the model and assigns the code explicitly. The integer primary key stays internal and remains
  the FK target for variants/images. See "Public codes" below for the cross-cutting rules.
  `CatalogManagerInterface` product-aggregate methods (`findProduct`, `findProductAdmin`,
  `updateProduct`, `deleteProduct`) take the `string $uuid`.
- Entities: `Category` (infinite nesting via `parent_id`, plus a `public_code` = `bdc-XXXXXX`), `Product`
  (`draft`/`published`, `uuid`, `primary_media_id`), `ProductImage` (gallery, `sort_order`), `ProductVariant`
  (auto-generated `sku` format `bdv-XXXXXX`, minted **only** by
  `EloquentCatalogManager::createProductVariant()`, which discards any inbound `sku` — **never accepted from
  client input and never regenerated on update**, integer
  `base_price` (the regular price, and the **only** price Catalog stores — promotional pricing is computed live by
  the Promotion module and read responses add `effective_price` + `discount`), JSON `attributes`, per-variant
  `type` (`image` or `color`, required), `media_id`, `is_default` **single-true invariant enforced at the application layer**).
- **Contract:** `CatalogManagerInterface` — full read/write surface for higher modules.
- **Atomic nested create:** `POST /api/v1/catalog/products` accepts an optional `variants`
  array. When provided, the product and all variants are created together inside a single
  `DB::transaction`. Validation enforces that exactly one variant has `is_default: true`.
  Omitting `variants` is valid — the standalone variant routes are unchanged.
- **Variant upsert on update:** `PATCH /api/v1/catalog/products/{uuid}` also accepts an
  optional `variants` array with upsert-by-ID semantics — known `id` already on this product →
  `updateProductVariant`; missing or unknown `id` → `createProductVariant` with auto-generated
  SKU; variants absent from the array are untouched. Invariant: at most one submitted variant
  may have `is_default: true`. All variant mutations are wrapped in the same `DB::transaction`
  as the product update.
- **Admin product index:** `GET /api/v1/catalog/products/admin` (auth + `catalog.product.view-admin`)
  returns products in **every** status (draft + published), newest first, paginated. Filters:
  `status` (`draft`/`published`), `category_id`, `min_price`/`max_price` (default variant), and
  `search` (LIKE on title, description, slug, or variant SKU). Product-level routes are addressed by
  `uuid` with a `->where('uuid', '[0-9a-fA-F\-]+')` constraint, so `GET /products/{uuid}` never
  shadows `/products/admin`.
- **Per-variant available stock on read responses.** Every variant object in a product/variant read
  response carries a read-only `stock` integer = available units for that SKU (physical − reserved),
  sourced from the **Inventory** module via `InventoryManagerInterface::getBatchStockBySkus()`
  (one page-wide batch call in `EloquentCatalogManager::paginateProducts`, so no N+1). A SKU with no
  inventory record reports `0`. `stock` is server-computed and never accepted from client input. Flows
  through `ProductVariantDTO::availableStock` → `ProductVariantResource` `stock` field.
- **No caching layer (deferred).** `CatalogServiceProvider` binds `CatalogManagerInterface` straight
  to `EloquentCatalogManager`. The previous `CachedCatalogManager` decorator + `config/catalog.php`
  were removed and will be reintroduced later; do not assume a cache exists.
- **No inline file uploads on product endpoints.** Pass `primary_media_id`,
  `gallery_media_ids`, or `variants.*.media_id` (pre-uploaded via `POST /api/v1/media`).
- **Hierarchical category product filtering:** filtering products by `category_id` (`/products`, `/categories/{id}/products`, `/products/admin`, `/campaigns/{slug}/products`) resolves the selected category and all of its descendants recursively via `CategoryHierarchy::descendantsOf()` before SQL pagination (`whereIn('category_id', $categoryIds)`). Ancestors and siblings are excluded. Invalid categories return 422 via FormRequest validation before expansion.
- **Product sort:** all listing endpoints (`/products`, `/categories/{id}/products`,
  `/products/admin`) accept `?sort=` ∈ {`cheapest`, `most_expensive`, `most_sold`, `rating`}. Price sorts
  order by the **default variant's** `base_price`; `most_sold` orders by a denormalized, indexed
  `products.sales_count` (exposed as `sales_count`, never client-accepted); `rating` orders by the derived
  average of denormalized `rating_sum`/`rating_count` (pure integer math, unrated last). Absent/invalid → newest-first
  default (invalid → 422). `sales_count` is kept current by the **Order** module: the hourly
  `orders:sync-sales-counts` command aggregates realized orders (`OrderStatus::soldStatuses()` =
  paid/processing/shipped) and pushes an absolute per-SKU tally through
  `CatalogManagerInterface::syncSalesCounts()` — Catalog resolves SKU→variant→product internally,
  so no cross-module join. The rating counters are kept current by the **Review** module's hourly
  `reviews:sync-product-ratings` via `CatalogManagerInterface::syncRatingSummary()` (see Review — key
  facts); product reads expose the derived `rating_average` + raw `rating_count`. All three listings also
  accept a `min_rating` filter (1–5, integer math, unrated products excluded).
- **Brands.** Flat lookup (`brands` table: `name`, unique `slug`, loose `media_id`, `is_active`) that
  products optionally belong to via a nullable `products.brand_id` FK (`nullOnDelete` — deleting a brand
  unlinks its products, never deletes them). Public reads (`GET /catalog/brands`, `GET /catalog/brands/{id}`);
  admin writes (`POST`/`PATCH`/`DELETE /catalog/brands/{id}`) behind `auth:sanctum` + `catalog.brand.*`.
  Logo attaches via inline `image` upload **or** pre-uploaded `media_id` (mutually exclusive, `prohibits`).
  `BrandDTO`/`BrandResource` expose the resolved `image_url`. Product read responses carry `brand_id`; the
  product list/admin endpoints accept a `brand_id` filter, and free-text `search` also matches brand name.
- Permissions: `catalog.category.{create,update,delete}`, `catalog.brand.{create,update,delete}`,
  `catalog.product.{view-admin,create,update,delete}`, `catalog.variant.{create,update,delete}`.
- **Variant shipping weight.** Nullable `product_variants.weight_grams` (whole grams — never decimal kilograms),
  accepted on variant + nested-product create/update requests, exposed on `ProductVariantDTO`/`ProductVariantResource`
  as `weight_grams`. Read by the Shipment Post tariff engine (via `getVariantsBySkus()`) and summed into the cart's
  `total_weight_grams`. Server-owned like every other price/weight field; `null` means "no weight captured" (dynamic
  postage then falls back to the static price).

### Inventory — key facts
- Tracks `quantity` and `reserved_quantity` per SKU. Available stock = `quantity − reserved_quantity`.
- All mutations use `DB::transaction()` + `lockForUpdate()` to prevent oversell race conditions.
- **Contract:** `InventoryManagerInterface` — `getStockBySku`, `getBatchStockBySkus`, `adjustStock`, `reserveStock`, `commitReservation`, `releaseReservation`.
- Exceptions: `StockNotFoundException` (unknown SKU), `InsufficientStockException` (available < requested).
- Permissions: `inventory.stock.manage`, `inventory.ledger.view`.

### Review — key facts
- **One entity, two jobs.** `Review` is both star rating and comment; there is no `comments` table and no
  separate Comment entity. Product subjects only today — `subject_type` is an enum-backed whitelist
  (`ReviewSubjectType`), so blog support later is a new enum case, never a schema change or a scattered
  `'product'` literal.
- **Subject references are loose columns.** `subject_type` + `subject_id` carry no FK and no Eloquent morph
  relation (same discipline as `media_id`). Review never imports Catalog's models; consuming modules resolve
  their own subjects via the batch `ReviewManagerInterface::getSummaryForSubjects()` (one page-wide call,
  no N+1). Review's public endpoint returns reviews only.
- **Verified-purchase gating is validation, enforced by Form Requests.** Purchase status is resolved
  server-side through `OrderManagerInterface::hasPurchasedProduct()` (realized statuses only — the same set
  `sales_count` uses) before rules run. A purchaser must send `rating` (int 1–5) and may attach pre-uploaded
  media; a non-purchaser sending `rating` or `gallery_media_ids` gets **422** — never silently dropped. Body-only
  comments are always allowed.
- **One review per `(user_id, subject_type, subject_id)`** (unique index). POST upgrades in place: **201 on
  create, 200 on the upgrade path**. Every write re-resolves `verified_purchase`, so a commenter who later buys
  the product adds rating/photos to their existing row via PATCH. Every edit resets `status=pending` — edited
  content is unmoderated content.
- **AI-generated reviews (from the ProductReviewAI module).** `reviews.user_id` is **nullable**; a published AI
  review has no user (no fake accounts), stores its persona in `author_name`, an optional `title`, and provenance
  in `is_ai_generated` + `ai_generation_id`. NULL user_ids are distinct in the unique index, so many AI reviews may
  attach to one product while the one-per-user rule still holds for authored reviews. The only publish path is
  `ReviewManagerInterface::createAiReview()` (born `approved`).
- **Public display (name, AI badge, display date).** Every public review has a non-empty `author_name` (AI persona, or
  the customer's full `name last_name` batch-resolved per page via `IdentityManagerInterface::getUserSummaries()`, or
  `config('review.fallback_author_name')`). The AI flag **is** public: `source` (`ReviewSource` enum `customer`|`ai`,
  derived from `is_ai_generated`) + `is_ai_generated`. `reviews.published_at` is the display date: customer reviews get
  their real `created_at` (model `creating` hook, never changed by edits/moderation); AI reviews get a random date from
  `AiDisplayDatePicker` in `PublishAiReviewAction` — within `review.ai_display_date_window_days` (default 60), never in
  the future, never before the product's `created_at` (`ProductReferenceDTO.createdAt`), no two AI reviews of one
  subject on the same minute. Public responses send the display date as both `published_at` and `created_at` and sort
  `newest` by it; admin endpoints (`AdminReviewResource`) show the real `created_at` beside `published_at`, `source`,
  `ai_generation_id`, `user_id`. Rating aggregates ignore dates.
- **PATCH /reviews/{uuid} is owner-only policy 403** (standard pattern — deliberately not driver-style 404
  scoping); unknown uuid → 404 before validation.
- **Public reads are approved-only, always.** `GET /api/v1/reviews` never honors a caller-passed `status`;
  sorts are `newest|highest|lowest`, with unrated rows kept below rated ones in both directions. Throttled with
  the `public` limiter; writes use `api`.
- **Moderation:** admin may move pending→approved/rejected and approved↔rejected (re-review); nothing
  transitions into `pending` — that state is system-only, set on create/edit. Single overwritable seller reply.
- **Rating sync mirrors `sales_count` structurally.** Catalog stores raw integer `products.rating_sum` +
  `rating_count`; the hourly `reviews:sync-product-ratings` command pushes absolute per-product tallies of
  approved+rated reviews through `CatalogManagerInterface::syncRatingSummary()` and zeroes products whose
  counters lapsed (self-correcting sweep — every pushed product has at least one review row, rows are never
  deleted). `rating_average` is derived at read time, never stored. An approved comment without a rating never
  moves the average ("4.3★ (8 ratings) · 12 reviews" is correct).
- **Permissions:** `review.create` (customer + admin), `review.view-admin` + `review.moderate` (admin only).
- Public code: `bdr-XXXXXX` in `reviews.uuid` (column name historical, like `products.uuid`).

### ProductReviewAI — key facts
- **Not the Review module.** Review owns customer reviews; ProductReviewAI owns external sources, collection, AI
  processing, draft generation, and the approval workflow. Its **only** write into reviews is
  `ReviewManagerInterface::createAiReview()` on approval — it never imports the `Review` model.
- **Adapter + factory, no source branching.** `ReviewSourceInterface` (`code`/`searchProducts`/`getProduct`/`getReviews`)
  with `DigikalaSource`; `ReviewSourceFactory` maps a stable **driver code** (stored on `review_sources.driver`, never a
  PHP namespace) to a concrete adapter. Future sources (Torob/Amazon) are a new adapter + a config block.
- **Replaceable AI provider.** `AIProviderInterface` (`complete()` is pure transport — prompt building + JSON parsing
  live in the actions) with `AvalAIProvider` (OpenAI-compatible `…/chat/completions`, default `deepseek-v4.1-flash`),
  resolved by `AIProviderFactory` from `config('product_review_ai.ai.provider')`.
- **Real integrations, fail-loud (no fake fallback).** Missing `AVALAI_API_KEY`/Digikala base URL throws
  `IntegrationUnavailableException`; a live call failure throws `ExternalSourceException`/`AiGenerationException`. The
  queued job catches these, marks the run `failed` with a reason, and writes the failure to `ai_review_generation_logs`
  — it never fabricates reviews. Tests mock the interfaces with test doubles, not production fakes.
- **Async two-stage pipeline.** `GenerateProductAIReviewsJob`: collect ~100 external reviews → stage-1 analysis (JSON:
  positives/negatives/profiles/features) → stage-2 generation (JSON `{reviews:[{name,rating,title,body}]}`, first-person
  Persian, varied personalities, AI-chosen ratings — not all 5). Scraping + AI never run in the HTTP request.
- **Auditable + immutable history.** Every run records the AI `model` + prompt `name`/`version` used (prompts are
  versioned in `ai_prompts`; editing = new version); drafts keep `published_review_id`; edits snapshot into
  `ai_generated_review_versions`; runs are never deleted. Generating for a product that already has approved AI reviews
  returns `{warning, existing_ai_reviews}` until `confirm:true`.
- **Prompts are server-resolved, never client-supplied.** No endpoint accepts a prompt name; the pipeline auto-picks the
  active `review_analysis`/`review_generation` prompt. Read-only `GET /api/v1/admin/ai-prompts[/{id}]` (admin) lets you
  browse prompt text/versions (filter by `name`/`active`). Editing prompts stays a data-layer/versioned concern.
- **Call logging (URL + response).** `DigikalaSource` and `AvalAIProvider` log every request's target URL and the
  response (success and failure) via `Log::` (`ProductReviewAI Digikala request` / `ProductReviewAI AvalAI
  request|response`), plus the per-run `ai_review_generation_logs` (including the raw AI output). Digikala's real shapes:
  v2 discovery search nests each product as a `{type:"product", data:{…}}` entry inside the listing widget's own
  `data.widgets[]` (walked recursively; filter/brand nodes ignored), and reviews return under `data.comments[]` — not
  `data.products` / `data.reviews`.
- **Product handle is the public code.** Product-scoped routes use `{product}` (`bdp-XXXXXX`/legacy hex), resolved to the
  internal integer id + AI context via `CatalogManagerInterface::findProductAdmin()` (that integer id is the review
  `subject_id`). Permission `product-review-ai.manage`, admin only — never support, never customer (plus the elevated
  `product-review-ai.view-logs` / `product-review-ai.retry`, also admin only — see "generation monitoring" below).

### ProductReviewAI — generation monitoring, lifecycle & recovery
- **Scope:** AI review generation runs only — never a generic queue monitor. Owned entirely by ProductReviewAI; product
  labels come from the new batch `CatalogManagerInterface::getProductReferencesByIds()` (→ `ProductReferenceDTO`:
  id/uuid/title/status, one query, any status) and `product_uuid` filters resolve through `findProductAdmin()`. Never
  query Catalog tables or Laravel's `jobs`/`failed_jobs` for business monitoring.
- **Endpoints** (`auth:sanctum` + `throttle:api`, `AiGenerationMonitorController`): `GET /api/v1/admin/ai-reviews/generations`
  (filters `status`/`product_uuid`/`source_id`/`created_by`/`model`/`date_from`/`date_to`, `sort=newest|oldest|longest_duration`,
  `per_page` 1–100 default 20 — out of range is **422, not clamped**), `GET …/generations/stats`, `GET …/generations/{id}`,
  `GET …/generations/{id}/logs`, `POST …/generations/{id}/retry`. Reads need `product-review-ai.manage`; logs with
  `diagnostics=1` also need **`product-review-ai.view-logs`**; retry also needs **`product-review-ai.retry`** (both new,
  seeded to `admin` only by `ProductReviewAIPermissionsSeeder`). The literal `generations` segment never collides with the
  numeric-constrained `/admin/ai-reviews/{generation|draft}` routes. Read side: `GenerationMonitorRepository` (explicit
  column list — never loads `analysis_json`/`request_context` for list rows; `withCount('reviews')`; one Catalog batch per page).
- **Execution status ≠ moderation.** `pending → processing → completed|failed` is the job; a `completed` run produced drafts
  that are still moderated by the unchanged approve/reject workflow. The detail endpoint reports draft moderation counts.
- **Stages** (`GenerationStage`): `queued → initializing → collecting_reviews → analyzing_reviews → generating_reviews →
  saving_drafts → finished`. `failed` is a *status*, never a stage; `failed_stage` keeps where it failed. No progress %.
- **All state transitions go through `Application/Support/GenerationLifecycle`** as conditional UPDATEs: claim
  (`WHERE status=pending`), stage/heartbeat/complete (`WHERE status=processing AND execution_token=mine`), fail (owned, or
  `pending` when unclaimed), reconcile (compare-and-set on status/stage/heartbeat/updated_at). Never `save()` execution columns.
  A losing write throws `GenerationOwnershipLostException` and the worker stops — a late worker can never turn `failed` into
  `completed`. Only the short draft insert at completion is transactional; nothing holds a lock across an HTTP/AI call.
- **Execution token** = Laravel payload uuid + `:` + delivery attempt (random outside a queue). A redelivered copy has a
  higher attempt, so it can never act on an earlier delivery's claim. `attempt_count` counts deliveries reaching the worker.
- **Failures:** `ProcessGenerationAction` catches pipeline errors, classifies them with `FailureClassifier` (explicit code
  on `HasFailureCode` exceptions — set from HTTP status / cURL errno 28 via `Infrastructure/Support/HttpFailure` / missing
  config — then exception type + stage, else `UNKNOWN_ERROR`; **never message matching**) and records `failure_code` +
  sanitized `failure_reason` + `failed_stage` + `finished_at`. It does not rethrow, so **a business-failed run has no
  `failed_jobs` row**. If recording the failure itself throws, that error is rethrown so `GenerateProductAIReviewsJob::failed()`
  (`RecordJobFailureAction`) retries the recording; `failed()` only fails runs still `pending` or owned by its own delivery,
  never a terminal run, and a `MaxAttemptsExceededException` redelivery never fails a run another worker owns.
  `TimeoutExceededException` (a subclass — check it first) → `PROCESSING_TIMEOUT`. New codes go in `GenerationFailureCode`.
- **Request snapshot** (`request_context`, `GenerationRequestContext` v1): product id/uuid/title/description, source id/code,
  mapping id + external id, count, AI provider + model, pinned analysis/generation prompt versions, collection limit. Written
  by `RequestGenerationAction`; the pipeline executes from it (model via `complete(..., ['model' => …])`, prompts via
  `PromptResolver::resolve($name, $version)`); legacy rows without it use the old behaviour. No secrets/PII in it.
- **Retry** (`RetryGenerationAction`): only `failed` runs; creates a NEW run with `retry_of_id` + a copy of the snapshot;
  never resets the original (appends `RETRY_REQUESTED` to its log). `retry_of_id` is **UNIQUE** → a run is retried at most
  once, the chain is linear, and concurrent requests collide on the index (409 `RETRY_ALREADY_EXISTS`). Not reproducible
  (no snapshot, source/mapping/prompt version/provider changed) → 409 `RETRY_CONTEXT_UNAVAILABLE`; non-failed → 409
  `GENERATION_NOT_FAILED`. Dispatch is after commit through `GenerationDispatcher` (also used by generate/regenerate): a push
  that throws fails the run `QUEUE_PROCESSING_ERROR` and returns **503** — never an orphaned `pending` row.
- **Three different retries — keep them apart:** HTTP retry (none in the adapters), queue delivery retry (disabled,
  `$tries = 1` — never enable it: it repeats paid AI calls), admin retry (the endpoint above).
- **Stuck detection:** `ai-reviews:detect-stuck-generations` (`app/Console/Commands`, registered by the module provider,
  scheduled `everyFiveMinutes()->withoutOverlapping()` in `routes/console.php`; `--dry-run` available) runs
  `DetectStuckGenerationsAction` with **`StuckGenerationPolicy` — the single rule set** also used by `is_suspected_stuck` and
  the stats count. Old `pending` → suspected only, never failed. `processing` inactive / over the timeout → suspected;
  started > `processing_timeout_seconds` **and** inactive → abandoned → `PROCESSING_TIMEOUT`, only when
  `auto_fail_abandoned` and `processing_timeout_seconds > queue.job_timeout`. The effective inactivity threshold is never
  below the longest single blocking stage (`DIGIKALA_MAX_PAGES × DIGIKALA_TIMEOUT` vs `AVALAI_TIMEOUT`) + 60 s, because
  **`last_heartbeat_at` is written only at stage boundaries — it is not a continuous heartbeat.** Legacy rows are judged by
  their real `updated_at`; nothing is fabricated. The scheduler (cron → `schedule:run`) and the queue worker are separate
  processes; both must run.
- **Config** (`config/product_review_ai.php`): `queue.job_timeout` (`PRODUCT_REVIEW_AI_JOB_TIMEOUT`, 1200 s = job `$timeout`)
  and `monitoring.*` (`PRODUCT_REVIEW_AI_PENDING_STUCK_AFTER` 900, `_INACTIVITY_STUCK_AFTER` 1200, `_PROCESSING_TIMEOUT` 1800,
  `_AUTO_FAIL_ABANDONED` true). **The queue connection's `retry_after` (`DB_QUEUE_RETRY_AFTER`, default 90) must exceed the
  job timeout** or a second worker receives the job while the first still runs (the claim prevents a second pipeline, but
  the delivery is wasted). `$timeout` is only enforced where pcntl exists (not on Windows).
- **Sanitization:** every diagnostic string leaving the API passes `DiagnosticSanitizer` (allow-listed summaries +
  `omitted_fields`; key masking + value redaction of bearer/`sk-`/`key=value`/JWT/long-hex/literal configured keys/emails/
  Iranian mobiles; stack traces stripped). Raw payloads are never returned by default. Logs stay append-only.
- **Migration** `2026_11_15_000101_add_execution_tracking_to_ai_review_generations_table` (additive, all nullable/defaulted,
  no backfill): `current_stage`, `failure_code`, `failed_stage`, `started_at`, `finished_at`, `duration_ms`,
  `last_heartbeat_at`, `attempt_count`, `execution_token` (hidden), `queue_job_uuid` (correlation only), `retry_of_id`
  (unique), `request_context`; indexes `(status, created_at)`, `(created_at)`, `(product_id, created_at)`, logs
  `(generation_id, created_at, id)`.

### Blog — key facts
- **HTML only, sanitized before persistence.** Article `content` (and autosave content) passes through
  `BlogHtmlSanitizerInterface` (allow-list; links forced `rel="noopener noreferrer nofollow"`; no script/style/iframe/
  `on*`/`style`/`javascript:`/`data:`). Never add `content_format`, Markdown, block JSON, or `reading_time_minutes`.
  Never sanitize with regex/`strip_tags`. Keep `blog.sanitizer.max_input_length` raised — the vendor default (20 KB)
  truncates articles. Comments are plain text.
- **One visibility rule.** `BlogPost::scopePubliclyVisible()` (published, `published_at <= now`, `unpublish_at` null or
  future, not deleted) starts every public query — including collections, placements, related, bookmarks, feed and
  sitemap. List queries select `BlogPost::listColumns()` (never the HTML) and hydrate through `BlogPostHydrator`
  (fixed query count: one Media batch, one Catalog batch, two viewer-state queries).
- **Workflow lives in `BlogPostStatus::allowedTransitions()`** and every move goes through `BlogPostWorkflow`
  (lock + assert + audit). `PublishBlogPostAction` is the only publication path (manual + scheduler) and is idempotent;
  `first_published_at` is set once. One endpoint per action — no generic "set status".
- **Edits are optimistic-locked** (`version` required → 409 on mismatch) and recorded as append-only revisions;
  restoring a revision is a new save. Status transitions don't bump `version`.
- **Slugs** are unicode (`BlogSlugger`), never follow title edits, and a published post's old slug goes to
  `blog_post_slug_history` (globally unique; resolves with `redirect` info). Slugs shaped like a `bdb-` code are invalid.
- **Cross-module only via contracts:** Media (`getMediaCollection`, `ownedByUser`), Catalog (`getExistingProductIds`,
  `getPublishedProductsByIds`), Identity (`getUserSummaries`, `getAdminUserIds`). No FK out of `blog_*` tables; no
  other module reads Blog tables (Notification uses `BlogManagerInterface`, Analytics uses events). Reverse
  "articles about a product" stays in Blog (`?product_id=`) so Catalog never depends on Blog.
- **Engagement counters (`blog_post_stats`) are Blog-owned and real:** likes/bookmarks move only on a real change,
  `comments_count` is recounted from approved non-deleted rows, views come only from the explicit
  `POST /blog/posts/{slug}/views` (bot-filtered, `Cache::add` dedup), never from GET.
- **Comments:** many per reader, start `pending`, replies only under approved comments (max depth 3), edits return to
  `pending`, deleted parents remain as placeholders while visible replies exist. Replied/Approved events fire on the
  **first** approval only.
- **Permissions, not roles:** `blog.view-admin`, `blog.post.*` (`update-own` = own draft only), `blog.*.manage`,
  `blog.comment.{create,view-admin,moderate,delete}`, `blog.analytics.view`. `customer` gets `blog.comment.create`;
  likes/bookmarks/follows/reports/reactions need authentication only.

### Per-variant order quantity limit — cross-module rule
- Catalog owns nullable `product_variants.max_quantity_per_order` and exposes it only through immutable `ProductVariantDTO`; `null` means no special limit and the minimum configured value is 1.
- `CatalogManagerInterface::getVariantsBySkus()` is the batch boundary for Cart and Order. Never import `ProductVariant` outside Catalog.
- Cart add/update reject excess quantities; guest merge may clamp to `min(combined, available stock, limit-or-infinity)`. Cart resources expose current/effective limits and validity.
- Order checkout aggregates by SKU and revalidates before any Order mutation, Inventory reservation, or Shipment hold. `order_items.max_quantity_per_order_snapshot` is historical only. Previous Orders are never counted.
### Cart — key facts
- **Dual identity:** authenticated users get a `user_id`-keyed cart; guests use a `session_id` (sent as `X-Session-Id` request header — auto-generated UUID if absent, echoed back as `X-Cart-Session-Id` response header).
- **Cart identification middleware** (`cart.identify`) runs on all cart routes. It calls `auth('sanctum')` without requiring it — no 401 for guests.
- **Stock validation** on every add/update via `InventoryManagerInterface::getStockBySku()`. The action re-throws Inventory exceptions as Cart-domain exceptions so the controller stays isolated.
- **Price enrichment** on every `getCart()` via `CatalogManagerInterface::findVariantBySku()` — all prices are integers (tomans, Money Unit Rule). `lineTotal` = `quantity × basePrice`.
- **No permissions required** — cart operations are self-service; ownership is enforced by the middleware.
- **Contract:** `CartManagerInterface` — `findOrCreateCart`, `getCart`, `addItem`, `removeItem`, `updateQuantity`, `clearCart`.

---

## 6. Commands

```bash
composer setup     # install deps, copy .env, key:generate, migrate, npm install + build
composer dev       # serve + queue:listen + pail (logs) + vite, all in parallel
composer test      # config:clear then full PHPUnit suite (in-memory SQLite)

php artisan serve
php artisan queue:listen
php artisan storage:link          # required once for public-disk media
php artisan test --filter=ProductsTest
./vendor/bin/pint                 # code style (run before finishing)
```

API docs (Scramble) are served at **`/docs/api`** when running locally.

---

## 7. Testing

- Tests live under `tests/Feature/<Module>/` (e.g. `tests/Feature/Catalog/ProductsTest.php`).
- The base `Tests\TestCase` provides helpers — **use these instead of hand-rolling auth/seeding**:
  - `actingAsAdmin()` / `actingAsCustomer()` — create a user, assign the role, `Sanctum::actingAs`.
  - `seedIdentityRolesAndPermissions()`, `seedCatalogPermissions()`, `seedMediaPermissions()`.
- Every state-mutating change needs tests for: happy path, validation failure, 404,
  invariant enforcement (Money Unit Rule, `is_default` single-true, slug uniqueness), and the
  auth matrix (401 unauthenticated / 403 unauthorized / 200 public).
- Run `composer test` (or a focused `--filter`) and keep the suite green before finishing.

---

## 8. Adding a new module — checklist

1. Scaffold the `Domain / Application / Infrastructure` blueprint (section 2).
2. Define `Domain/Contracts/*Interface` (the public API) + immutable `Domain/DTOs/*`.
3. Implement Eloquent models (private), repositories, and the concrete Manager under
   `Infrastructure/Persistence/`.
4. Write Actions (`handle()`, transactional, depend on Contracts) for every mutation.
5. Add `Http/Controllers` (thin), `Http/Requests` (validation + permission `authorize()`),
   `Http/Resources` (accept DTOs).
6. Add `Domain/Policies/*` delegating to `$user->can('module.entity.action')`, typehinted
   against `Authorizable`.
7. Define routes in `Infrastructure/Routes/api.php` with the full
   `api/v1/<module>` prefix; gate writes behind `auth:sanctum`.
8. Seed permissions in a module seeder; grant them to `admin`.
9. Create the `*ServiceProvider` (bind contracts in `register()`, load routes/migrations +
   register policies in `boot()`) and **register it in `bootstrap/providers.php`**.
10. Write feature tests covering the full matrix. Run `composer test` + Pint.
11. Update `AGENT_CONTEXT.md` (ledger), `README.md`, and `CHANGELOG.md`.

---

## 9. Definition of done

- Module boundaries respected (no cross-module models/joins; only Contracts + DTOs).
- Money Unit Rule and Loose-Media-Coupling honored.
- Authorization is permission-based via policies/Form Requests; 401/403/public matrix correct.
- Tests added/updated and `composer test` is fully green.
- Pint clean.
- `AGENT_CONTEXT.md`, `README.md`, and `CHANGELOG.md` updated to reflect the change.
