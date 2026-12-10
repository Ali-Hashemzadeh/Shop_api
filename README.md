# Shop API

A production-grade e-commerce backend built as a **modular monolith** on Laravel 12. Each business domain lives in its own self-contained module with hard isolation boundaries, making the codebase trivially splittable into microservices later — without paying microservices DevOps costs today.

---

## Tech Stack

| Layer | Technology |
|---|---|
| Framework | Laravel 12 |
| Language | PHP 8.2+ |
| Authentication | Laravel Sanctum (token-based) |
| Authorization | Spatie Laravel-Permission (RBAC) |
| API Documentation | Dedoc Scramble (auto-generated from code) |
| Testing | PHPUnit 11 |
| Storage | Laravel Storage (local disk via public symlink) |

---

## Architecture: Modular Monolith

The application is divided into independent modules under `Modules/`. Each module is a self-contained bounded context that owns its own models, migrations, routes, business logic, and service provider.

### Module Isolation Rules

1. **No model sharing across modules.** A module never imports another module's Eloquent model.
2. **Contract-based communication.** Cross-module calls happen exclusively through published `Domain/Contracts/` interfaces resolved from the service container.
3. **DTOs at the boundary.** Data crossing a module wall is carried in immutable Data Transfer Objects, never raw Eloquent models.
4. **No cross-module database joins.** Each module queries only its own tables.

### Module Directory Layout

```
Modules/
└── [ModuleName]/
    ├── Domain/
    │   ├── Models/        # Eloquent models (private to this module)
    │   ├── Contracts/     # Public interface contracts for other modules
    │   ├── DTOs/          # Immutable data carriers crossing the boundary
    │   └── Policies/      # Laravel authorization policies
    ├── Application/
    │   └── Actions/       # Single-responsibility command handlers
    └── Infrastructure/
        ├── Http/           # Controllers, Form Requests, API Resources, Middleware
        ├── Persistence/    # Migrations, Repositories, Seeders
        ├── Providers/      # Module service provider
        └── Routes/         # Module route file
```

---

## Engineering Standards

### Financial Integrity — The Cents Rule
All monetary values are stored and processed as **raw integers** representing the smallest currency unit (rials for Persian locale). Floats are completely forbidden for financial fields. The HTTP layer casts whole-number strings to `int` via `prepareForValidation()` before the `integer` validation rule fires, so form-encoded requests work naturally.

### Loose Media Coupling
Tables outside the Media module never use cascading foreign keys to the `media` table. They store `media_id` as a plain `unsignedBigInteger` nullable column. This lets the Media module evolve independently without breaking other schemas.

### Test-Driven Mutations
Every Action and Repository method that mutates state has matching feature tests covering: happy path, validation failure, not-found (404), invariant enforcement, and authorization (401/403).

### Customer-Facing Public Codes
Products, variants, orders, payments, shipments, addresses, categories and reviews each carry a short, human-safe
code — `bdp-K92XMQ`, `bdv-R7P4NZ`, `bdo-Q8M2XC`, `bdt-W4N7KP`, `bds-Z9C3TR`, `bda-H7Q9CM`, `bdc-T4K8NP`,
`bdr-M2X9KQ`. The `bd`
namespace comes from the required `PUBLIC_CODE_NAMESPACE` env key; the six-character suffix is CSPRNG output
over `23456789ABCDEFGHJKMNPQRSTUVWXYZ` (no `0`/`O`/`1`/`I`/`L`, so a code cannot be misread). They are built
only by `App\Support\PublicCodeGenerator`, are server-owned (never client-writable, never regenerated, never
reused), and are **additive** — numeric ids remain the key for every foreign key, join, contract and scheduled
job. Existing product UUIDs, variant SKUs and `SH-*` shipment codes were never rewritten and still resolve.
Codes are searchable by exact match on the public product, category, order and address list endpoints; order
and address search is always scoped to the authenticated user. See `AGENT_CONTEXT.md` §2b.

---

## Modules

### Identity (Complete)
Handles OTP + password authentication, user profiles, multi-role RBAC, shipping provinces/cities, and user delivery addresses.

- **Key entities:** `User`, `Address` (province/city/postal code plus a map pin — `latitude`/`longitude`, required on create, and an optional `map_address` line), `Province`, `City`
- **Public contract:** `IdentityManagerInterface` — `isAdmin()`, `isDeliveryUser()`, `getUserSummary()`, `getAdminUserIds()`, `getDeliveryUserIds()`, `getOwnedAddressSnapshot()`. The only authorized way for other modules to ask about a user or freeze one of their addresses without importing Identity's models.
- **Roles:** `admin`, `customer`, and `delivery`. **A delivery worker holds `customer` *and* `delivery`** — a courier is a shopper who also delivers, so the `delivery` role carries only the two extra fulfillment permissions and never duplicates the customer bundle. Granting it is additive and idempotent; it never removes an existing role.
- **Admin user management:** `POST /api/v1/admin/users` creates a `customer` or `delivery` account (`admin` is not creatable). No password or temporary secret is issued — the phone number is the credential, and the new account signs in through the existing OTP flow, optionally adding a password later. `POST /api/v1/admin/users/{user}/delivery-role` turns an existing account into a delivery worker (a phone number is required), and `GET /api/v1/admin/users?role=delivery` lists drivers. Permissions: `profile.create-any`, `profile.assign-delivery` — and creating somebody directly as `delivery` needs both, so the create endpoint is not a way around the grant endpoint. Runtime role/permission administration lives under `/api/v1/admin/roles` and `/api/v1/admin/permissions` (`rbac.view` / `rbac.manage`) — see "Admin Roles & Permissions" below.
- **Auth pattern:** Split-auth onboarding over Sanctum tokens + Spatie roles (`admin`, `customer`). `POST /api/v1/auth/check-user` (`phone_number`) returns `is_new_user` + `allowed_methods`: unknown phones get `["otp"]` (must verify ownership first), known phones get `["password", "otp"]`. `POST /api/v1/otp/request` (phone `09xxxxxxxxx`, optional `name`) finds-or-creates the user and sends a hashed, short-TTL code; `POST /api/v1/otp/verify` (phone, code, device_name, optional `name`/`password`) consumes the single-use code, optionally sets a hashed password, and mints a token. Sign-up and login are the same flow.
- **Password login:** `POST /api/v1/auth/login-password` (`phone_number`, `password`, optional `device_name`) verifies via `Hash::check()` and mints a Sanctum token. Bad phone / wrong password / password-less account all return a generic **401 `Invalid credentials.`** Passwords are stored hashed (`Hash::make()`); accounts may remain OTP-only (`password` is nullable).
- **OTP delivery:** swappable `OtpSenderInterface`, bound to a log-only `LogOtpSender` placeholder until the SMS gateway is connected. Tunables in `config/identity.php` → `otp.length`, `otp.ttl_minutes`.

### Media (Complete)
Lightweight, high-performance file upload handler and storage ledger.

- **Key contract:** `MediaManagerInterface` — accepts an `UploadedFile`, persists it to the local disk, and returns a `MediaDTO` with the public URL.
- **Pattern:** No other module handles raw file I/O; they delegate to `MediaManagerInterface` and store the returned `media_id`.
- **Endpoints:** `POST /api/v1/media` (standalone upload, requires `media.upload` permission) and `DELETE /api/v1/media/{id}` (requires `media.delete` permission). Enables the pre-upload SPA flow: upload → receive `media_id` → pass to any Catalog write endpoint.

### Catalog (Complete)
Controls the storefront presentation layer: hierarchical categories, products with multi-image galleries, and purchasable product variants.

- **Key entities:** `Category` (infinite nesting via `parent_id`), `Product` (`draft`/`published` status), `ProductImage` (gallery with sort order), `ProductVariant` (unique SKU, integer prices, JSON attributes, per-variant image, `is_default` single-true invariant)
- **Per-order variant limit:** ProductVariant.max_quantity_per_order is nullable (
ull = unlimited by Catalog, minimum configured value 1). It applies independently to each cart/order; previous Orders are not counted. Variant reads expose it and an effective maximum bounded by current available Inventory.
- **Key contract:** `CatalogManagerInterface` — full read/write surface consumed by higher-level modules (e.g. Orders, Inventory)
- **Authorization:** Public read endpoints require no auth. Write endpoints and the admin product view require `auth:sanctum`; authorization is permission-based (`catalog.category.*`, `catalog.product.*`, `catalog.variant.*`) enforced via Laravel policies — any user granted a specific permission can act, independent of role.
- **Pagination:** List endpoints return `LengthAwarePaginator` with a `{data, links, meta}` envelope. `per_page` (1–100) and `page` are documented automatically by Scramble.
- **Product sort:** listing endpoints accept `?sort=cheapest|most_expensive|most_sold|rating`. Price sorts use the default variant's `base_price`; `most_sold` uses a denormalized `sales_count` kept in sync hourly from realized orders (Order module's `orders:sync-sales-counts` → `CatalogManagerInterface::syncSalesCounts()`); `rating` orders by the derived average of synced `rating_sum`/`rating_count` (Review module's hourly sync). All listings also accept `min_rating=1..5`. Invalid values → 422.
- **Image input:** Write endpoints accept images two ways — either send a `media_id` (pre-uploaded via the Media endpoint) or attach the file inline as `multipart/form-data`. The two are mutually exclusive per field. Inline fields: `image` on category create, `primary_image` + `gallery[]` (index sets sort order) on product create/update, and `variant_image` on variant create/update. These multipart fields are documented in Scramble via `#[BodyParameter]` attributes.

### Inventory (Complete)
Tracks physical and reserved stock per SKU with an append-only audit ledger and full reservation lifecycle support.

- **Key entities:** `InventoryStock` (sku, quantity, reserved_quantity), `InventoryLedgerEntry` (immutable audit rows — no `updated_at`)
- **Key contract:** `InventoryManagerInterface` — `getStockBySku`, `getBatchStockBySkus`, `adjustStock`, `reserveStock`, `commitReservation`, `releaseReservation`. Available stock = `quantity − reserved_quantity`.
- **Concurrency safety:** All mutations use `DB::transaction()` + `lockForUpdate()` to eliminate oversell races.
- **Authorization:** Public stock reads require no auth. `POST /adjust` and `GET /sku/{sku}/ledger` require `auth:sanctum` + `inventory.stock.manage` / `inventory.ledger.view` respectively.

### Cart (Complete)
Provides guest and authenticated shopping carts with real-time stock validation and Catalog-enriched item pricing.

- **Key entities:** `Cart` (user_id or session_id keyed), `CartItem` (cart_id, sku, quantity — unique per cart)
- **Key contract:** `CartManagerInterface` — `findOrCreateCart`, `getCart`, `addItem`, `removeItem`, `updateQuantity`, `clearCart`.
- **Session identity:** Authenticated users are identified by `user_id`; guests use an `X-Session-Id` request header. If the header is absent, the middleware auto-generates a UUID and echoes it back as `X-Cart-Session-Id` in the response.
- **Stock validation:** Every `addItem` / `updateQuantity` call checks live inventory via `InventoryManagerInterface`. Insufficient stock or unknown SKU returns 422.
- **Catalog enrichment and limits:** `getCart()` batch-loads immutable variant DTOs. Add/update reject quantities above current stock or `max_quantity_per_order`; merge clamps to the lower bound. Cart items expose the configured/effective maximum, remaining addable quantity, and validity for stale carts.
- **Authorization:** No permissions required — cart operations are self-service.

### Order (Complete)
Immutable financial contract anchor. Converts a validated cart into a locked order, atomically reserves inventory, and enforces a 15-minute checkout TTL via a scheduled command.

- **Key entities:** `Order` (status, snapshotted `shipping_address`/`shipment_snapshot`/`customer_snapshot` JSON, integer totals), `OrderItem` (snapshotted sku, product_title, price_per_unit, line_total, `product_snapshot` JSON — all integers where monetary)
- **Key contract:** `OrderManagerInterface` — `createOrderFromCart`, `markAsPaid`, `markAsComplete`, `getUserOrders`, `findOrder`.
- **Checkout flow:** `POST /api/v1/orders` first aggregates cart quantities by SKU and batch-revalidates current Catalog limits. Only then does it replace a pending order, snapshot prices/rules/shipping, reserve Inventory, and hold Shipment capacity in one transaction. The cart remains until successful payment; quantity failure changes nothing.
- **TTL enforcement:** `orders:cancel-expired` runs every minute and cancels pending orders older than 15 minutes, releasing their inventory reservations.
- **Price snapshot:** Order items store prices at creation time and never change, even if the catalog is updated.
- **Customer & product snapshots:** Orders are historical records — later profile or catalog edits must never alter them. `customer_snapshot` (`name`, `last_name`, `phone`, `email`) is captured once via `IdentityManagerInterface::getUserSummary()` (no `User` model import into Order). `product_snapshot` (`title`, `sku`, `image_url`, `attributes`) is built entirely from the already-enriched `CartItemDTO` — no second Catalog call, no `Product`/`ProductVariant` model import into Order.
- **Shipment selection:** Checkout takes `shipment_method_code` (+ `address_id?`, `delivery_slot_id?`); the order stores an immutable `shipment_snapshot`. The legacy `shipment_method_id` column is retained (nullable) for backward compatibility but is no longer written.
- **Authorization:** Requires `auth:sanctum` + `order.create` permission. Customers receive this permission by default.

### Shipment (Complete)
Fulfillment lifecycle from checkout through payment to delivery, postal handoff, or store pickup. The four methods are fixed and **configuration-backed** (`config/shipment.php`) — there is no `shipment_methods` table.

- **Methods (by code):** 21 Iran Post 1405 postal methods (e.g. `post_registered_parcel`, `post_intercity_d3_parcel`; postal — end at `handed_to_post`, tracking number shown), `local_delivery` (dated slot required, capacity-limited), `in_person_pickup` (free, no address). `post_standard`/`post_express` are retired and kept readable for historical orders; `post_standard` («پست عادی») is also the fixed-price fallback below.
- **Missing-weight fallback (Normal Post):** if any cart item has a missing, zero or negative shipping weight, the 1405 methods are withdrawn for that cart and `post_standard` is offered instead at the flat `SHIPMENT_POST_STANDARD_PRICE` (integer tomans, the final charge — no surcharge, postal tax or packaging; `pricing_mode: "fixed_missing_weight_fallback"`). Checkout enforces the same rule from freshly re-read Catalog weights. Switch: `SHIPPING_MISSING_WEIGHT_FALLBACK_ENABLED`.
- **Postal pricing (Iran Post 1405):** every enabled postal method in `GET /shipment/methods` is priced for the caller's cart with the same engine checkout uses — base tariff + started-kg extra weight, 20 % Tehran/Alborz **or** 15 % metropolitan, 5 % large province, island / fragile / electronic-service fees, 10 % postal tax, and a flat 50,000-toman packaging fee per postal order — and returned with an itemised `price_breakdown`. Fail-closed: an unpriceable method is `available:false` with `price:null` and an `unavailable_code`, and a 422 at checkout (there is no static postal price). Per-method `SHIPPING_ENABLE_POST_*` toggles, route-coverage allow-lists (bypassable with `SHIPPING_POST_ALLOW_UNVERIFIED_ROUTES=true` — a shop offer policy, **not** a guarantee that Iran Post runs the service on that route), and fees live in `config/shipping.php`; tariffs live in `postal_tariffs_1405`. Details, deployment plan and the frontend migration guide: [`POST_1405_SHIPPING.md`](POST_1405_SHIPPING.md). Verify a deployment with `php artisan shipping:post-1405:verify`.
- **Key contract:** `ShipmentManagerInterface` — `getAvailableMethods`, `getAvailableDeliverySlots`, `validateSelection`, `holdForPendingOrder`, `releasePendingOrder`, `activateForPaidOrder`, `findForOrder`. Supported-region rule isolated behind `LocalDeliveryEligibilityInterface`.
- **Service area:** set `SHIPMENT_LOCAL_DELIVERY_CITY_IDS` (and/or `SHIPMENT_LOCAL_DELIVERY_PROVINCE_IDS`) to the region you deliver to yourself — comma-separated ids, matching on either list. The area controls local delivery only: the Iran Post 1405 methods are evaluated independently (urban post can be offered beside local delivery in the origin city; intercity post is offered to other cities in the same province). Only the Normal Post missing-weight fallback is withdrawn inside the area (`unavailable_code: inside_local_delivery_area`, 422 at checkout). In-store pickup always stays available. Leave both empty to disable the restriction: local delivery is then offered everywhere.
- **Lifecycle:** a held local-delivery slot is reserved at pending-order creation, confirmed when the order is **paid**, released on cancel/expiry. The operational `shipments` record is created only when the order becomes paid (idempotent by `order_id`, at the shared `markAsPaid` path, which also commits inventory once).
- **Status mapping:** shipment → order summary (`handed_to_post`/`out_for_delivery` → `shipped`; `delivered`/`picked_up` → `completed`). Postal tracking intentionally ends at `handed_to_post`.
- **Slots:** `shipment:generate-delivery-slots` generates dated cinema-session slots from recurring working periods (idempotent, scheduled daily). `POST /admin/shipment/delivery-slots/generate` triggers the identical run on demand — useful in local development, where no cron is running. Remaining capacity = capacity − admin-reserved − active reservations; overbooking prevented with row locks.
- **Default working hours** are seeded (Sat–Thu, 09:00–13:00 and 16:00–21:00, Friday closed) as *starting values only* — the admin owns the schedule from there via `/admin/shipment/delivery-working-periods`, and re-seeding never overwrites those edits.
- **Working-period admin API:** GET/POST /api/v1/admin/shipment/delivery-working-periods and PATCH/DELETE /api/v1/admin/shipment/delivery-working-periods/{id} manage recurring weekday templates through existing shipment.slot.view-admin / shipment.slot.manage permissions. Same-day periods cannot overlap; changes affect future generation and do not rewrite existing dated slots.
- **Delivery workers (local delivery only):** an admin assigns a driver with `POST /admin/shipments/{publicCode}/assign-delivery` (`shipment.delivery.assign`). Postal and pickup shipments cannot be assigned, nor can finished ones; the target must hold the `delivery` role and have a phone. Reassignment is allowed and audited in `shipment_delivery_assignments` (the open row is the current assignment); re-assigning the current driver is a silent no-op. The driver is notified in-app **and** by SMS. **A local delivery cannot be dispatched without an assigned driver** (422) — on the first dispatch and on the retry after a failed attempt alike. Admin still owns dispatch.
- **Customer handoff code:** when a local delivery goes out, the customer is SMSed a random numeric code (6 digits by default, `SHIPMENT_DELIVERY_CODE_LENGTH`). **Only a hash is stored** — the code appears in no API response, no stored notification, no history row, and no log. The courier must quote it back to close the delivery, and so must an admin: there is no code-free override. A failed attempt invalidates the code and the next attempt issues a new one, so a code is only ever good for the attempt it belongs to. Lost codes are *reissued*, never recovered: `POST /admin/shipments/{publicCode}/resend-delivery-code` (`shipment.delivery.resend-code`) mints a new one, retires the old one, and sends SMS only. Guessing is bounded by a dedicated `delivery-confirm` rate limiter keyed by driver + shipment (`SHIPMENT_DELIVERY_CONFIRM_MAX_ATTEMPTS`, default 5/min → 429).
- **Driver API:** `GET /api/v1/delivery/shipments`, `GET /api/v1/delivery/shipments/{publicCode}`, `POST /api/v1/delivery/shipments/{publicCode}/mark-delivered` (`code` required). Couriers never use `/admin/shipments`. Every query is scoped to their own assigned local deliveries, so another driver's shipment returns **404** rather than 403 — indistinguishable from one that does not exist. The response carries the frozen address (including the map pin), the delivery slot, and the customer's name and phone; it carries no order totals, coupon, or payment data.
- **Endpoints:** customer `GET /shipment/methods`, `/shipment/delivery-slots`, `/shipments/{publicCode}`, `/orders/{order}/shipment`; delivery worker `/delivery/shipments*`; admin `/admin/shipments*` (business-action POSTs) and `/admin/shipment/delivery-slots*`.
- **Authorization:** permission-based (`shipment.*`); customer gets `shipment.view-own`, delivery gets `shipment.delivery.view-assigned` + `shipment.delivery.complete-assigned` only, admin gets all.

### Notification (Infrastructure ready — business events pending)
In-app notification storage plus multi-channel delivery. The module owns no business copy: the caller supplies the type, title, message, `data` payload, and channel list.

- **Channels:** `database` (in-app row) and `sms`. `NotificationChannelInterface` + `NotificationChannelFactory`; email and push are intentionally not implemented.
- **Key contract:** `NotificationManagerInterface` — `send(NotificationRequestDTO)`, `getUserNotifications`, `markAsRead`, `unreadCount`.
- **Tables:** `notifications` (`user_id`, `type`, `title`, `message`, JSON `data`, `read_at`) and `notification_deliveries` (external-attempt audit: `channel`, `status`, `provider`, `provider_reference`, `sent_at`, `failed_at`, `error`; `notification_id` is nullable because an SMS-only notification has no in-app row).
- **SMS is optional:** template names are the internal `NotificationTemplate` enum. If the active provider has no template id configured for one, the message is **skipped** — logged, recorded as a `skipped` delivery, never thrown and never counted as a failure. A recipient with no phone on file is skipped too.
- **Failure isolation:** a real SMS failure (provider down or rejecting) creates a *failed delivery record* — it never throws into the caller and never rolls back a payment or shipment.
- **Boundaries:** the recipient's phone comes from `IdentityManagerInterface::getUserSummary()`; SMS leaves only through `SmsManagerInterface`. No SMS provider is ever referenced here.
- **Endpoints:** `GET /api/v1/notifications`, `POST /api/v1/notifications/{id}/read` (`auth:sanctum`, `notification.view-own` / `notification.mark-read-own`; another user's notification returns 403).
- **Wired to the business flows via events.** Business modules dispatch primitives-only integration events; listeners in this module react. Nothing else calls `NotificationManagerInterface`.

| Event | Raised when | Customer | Admin |
|---|---|---|---|
| `OrderPaidEvent` | `markAsPaid` completes a real pending → paid transition | in-app + SMS | in-app for every admin; **SMS only for the admins selected** in the recipient settings |
| `PaymentFailedEvent` | server-side gateway verification rejects the payment | in-app | — |
| `OrderCancelledEvent` | customer or operator cancels an order | in-app + SMS | — |
| `ShipmentPreparingStartedEvent` | shipment enters `preparing` | SMS | — |
| `ShipmentReadyForPickupEvent` | pickup shipment reaches `ready_for_pickup` | in-app + SMS | — |
| `ShipmentHandedToPostEvent` | postal shipment reaches `handed_to_post` | in-app + SMS (order code + tracking code) | — |
| `ShipmentOutForDeliveryEvent` | local delivery reaches `out_for_delivery` | in-app + **one** SMS (order code + handoff code) | — |
| `ShipmentDeliveredEvent` | shipment reaches `delivered` | in-app + SMS | — |

> The generic `ShipmentSentEvent` was split into the three shipment events above. The
> `shipment_sent` notification **type** stays defined because rows written before the split
> still carry it — history is never rewritten — but nothing raises it any more.

**Who gets the paid-order admin SMS** is configured, not hard-coded. `GET`/`PUT
/api/v1/admin/notifications/admin-order-paid-sms-recipients` (permission
`notification.admin-sms-recipients.manage`) list every admin with a selected flag and replace
the selected set. Storage is Notification-owned (`notification_recipient_preferences`, keyed
by user + notification type + channel); `user_id` is a loose Identity reference and admin-ness
is verified through `IdentityManagerInterface`, never an FK or a join.

- **Transaction-safe:** every listener implements `ShouldHandleEventsAfterCommit`, so a rolled-back business transaction sends nothing. Repeat payment callbacks cannot duplicate notifications — the already-paid early return in `markAsPaid` means the event is never re-dispatched.
- **Silent by design:** the internal pending-order replacement during checkout, TTL order expiry, and in-store `picked_up`.

### Sms (Infrastructure ready)
Provider abstraction for notification SMS: provider selection, provider-specific formatting, nothing else.

- **Internal message format:** `SmsMessageDTO { receiver: "09121234567", template: "payment_success", parameters: { "OrderId": 123 } }`. Template names and parameter names are ours and never change per provider.
- **Providers:** `smsir` (translates to SMS.ir's `{mobile, templateId, parameters:[{name,value}]}` and `98…` numbering), `log` (dev default), `fake` (tests). Selected with `SMS_PROVIDER`; add a provider by implementing `SmsProviderInterface` and registering it in `SmsProviderFactory`.
- **Config:** `config/sms.php` — API key, endpoint, and per-template ids come from `SMS_SMSIR_*` env keys. No business parameter names in env. A template id left empty simply means that message is not sent.
- **Three outcomes:** `SmsResultDTO` is success, `skipped` (nothing attempted — not configured for that template), or failure (a real attempt that did not succeed).
- **Separate from OTP:** Identity's `OtpSenderInterface` is untouched. Same vendor, different responsibility.

### Analytics (Complete)
Reporting and read-model authority for sales, performance, customer lifetime statistics, and delivery metrics.

- **Design:** Decoupled event-driven read model. Never queries other modules' database tables or imports their Eloquent models.
- **Key Tables:** `analytics_daily_sales`, `analytics_product_sales`, `analytics_variant_sales`, `analytics_category_sales` (with ancestor hierarchy propagation), `analytics_customer_stats`, `analytics_payment_stats`, `analytics_delivery_stats`, `analytics_driver_stats`, `analytics_discount_usage`, `analytics_coupon_usage`, `analytics_product_categories`.
- **Public Contract:** `AnalyticsManagerInterface` — `getDashboard()`, `getSales()`, `getProducts()`, `getCustomers()`, `getDelivery()`.
- **Authorization:** `analytics.view` permission required on all `/api/v1/admin/analytics/*` routes.

### Review (Complete)
One entity — `Review` — that serves as both star rating and comment in a single record. Product subjects only today; blog support later is an enum case, not a schema change.

- **Subject references:** loose columns (`subject_type` enum whitelist + `subject_id`, no FK, no morph map) — the same discipline as `media_id`. Review never imports Catalog's models; Catalog batch-enriches products via `ReviewManagerInterface::getSummaryForSubjects()` (one call per page, no N+1).
- **Verified-purchase gating:** purchase status is resolved server-side via `OrderManagerInterface::hasPurchasedProduct()` and enforced by validation. Purchasers must rate (int 1–5) and may attach pre-uploaded media ids; non-purchasers may comment only — sending `rating` or `gallery_media_ids` is a 422, never silently dropped.
- **One review per user per subject** (unique index): POST upgrades in place — 201 on create, 200 on the upgrade path. Every edit re-resolves purchase status and resets `status=pending` for re-moderation.
- **Rating aggregation mirrors `sales_count`:** the hourly `reviews:sync-product-ratings` command pushes absolute tallies of approved + rated reviews through `CatalogManagerInterface::syncRatingSummary()`. Catalog stores raw `rating_sum`/`rating_count`, derives `rating_average` at read time, and adds `sort=rating` + a `min_rating` filter to all product listings. An approved comment without a rating never moves the average.
- **Endpoints:** public `GET /api/v1/reviews?subject_type=&subject_id=` (approved-only regardless of any `status` param; sorts `newest|highest|lowest`); writes `POST /api/v1/reviews`, `PATCH /api/v1/reviews/{uuid}` (owner-only, 403 policy); admin `GET /api/v1/admin/reviews`, `PATCH /api/v1/admin/reviews/{uuid}/status` (approved/rejected only — nothing re-enters `pending`), `POST /api/v1/admin/reviews/{uuid}/reply` (single overwritable reply).
- **Display:** every response has a non-empty `author_name` (customer full name via Identity, AI persona, or `REVIEW_FALLBACK_AUTHOR_NAME`), plus `source` (`customer`|`ai`) / `is_ai_generated` for an AI badge. `published_at` is the display date: real time for customer reviews, a random date within `REVIEW_AI_DISPLAY_WINDOW_DAYS` (default 60, never before the product existed, distinct minutes per product) for AI reviews. Public `newest` sorts by it; admin endpoints also show the real `created_at`.
- **Authorization:** permission-based — `review.create` (customer + admin); `review.view-admin`, `review.moderate` (admin only). Public code: `bdr-XXXXXX`.

### Wishlist (Complete)
Two independent, per-customer features — product **likes** and one-shot **"notify me when available"** subscriptions. A pure leaf module: it imports no other module and deals only in primitives, so the dependency graph stays acyclic (Catalog owns the HTTP surface and calls `WishlistManagerInterface`; Notification calls it to claim restock subscribers).

- **Two decoupled tables, loose refs (no FKs):** `product_likes` (`unique(user_id, product_id)`) and `availability_subscriptions` (`unique(user_id, sku)`, nullable `notified_at`). Liking never subscribes, and subscribing never likes. A deleted product/user leaves rows inert (no cascade anywhere in the codebase); the liked-products page drops a like whose product is no longer published.
- **Availability is one-shot, SKU-specific.** The subscription identifies the exact variant SKU, so a restock of a sibling variant never notifies the wrong customer. After the alert fires, `notified_at` is stamped; re-subscribing reactivates the row.
- **Per-user read-back, no N+1:** `ProductResource.is_liked` and `ProductVariantResource.availability_notification_requested`, resolved for the authenticated caller in one batch query per page; `false` for guests.
- **Restock is event-driven, never polled.** Inventory publishes `InventoryRestockedEvent` (primitives only) when available stock (`quantity − reserved_quantity`) crosses `0 → positive` (in `adjustStock`/`releaseReservation`). Notification's `SendProductAvailableNotifications` listener (`ShouldHandleEventsAfterCommit`) reuses `NotificationManagerInterface` + `SmsChannel` to send an in-app notification and a best-effort SMS (`product_available`). Subscribers are claimed atomically (`lockForUpdate`), so a retried/duplicated event or concurrent workers never double-notify, and the subscription is consumed. A rolled-back restock notifies nobody.
- **Endpoints** (all `auth:sanctum`, self-service, caller-scoped — no `user_id` from the client, no permission): `POST`/`DELETE /api/v1/catalog/products/{uuid}/like` → `{ "liked": bool }`; `GET /api/v1/catalog/liked-products` (paginated, ordinary `ProductResource`); `POST`/`DELETE /api/v1/catalog/variants/sku/{sku}/availability-notification` → `{ "availability_notification_requested": bool }`.

### Blog / CMS (Complete)
An editorial Blog (`Modules/Blog/`) with workflow, scheduling, revisions, SEO, shoppable articles and a real discussion system. It depends only on the Media, Catalog and Identity contracts; Notification and Analytics consume its primitives-only integration events. Catalog does not depend on Blog — "articles about a product" is answered by Blog (`GET /api/v1/blog/posts?product_id=`).

- **Articles** carry a public code `bdb-XXXXXX` (response `id`) and a unicode slug (Persian slugs work). `content` is **HTML only**, sanitized server-side with an allow-list (`symfony/html-sanitizer` behind `BlogHtmlSanitizerInterface`) before it is stored; the API returns the stored HTML.
- **Workflow:** `draft → in_review → approved → scheduled | published → archived` (+ return to draft), one endpoint per action, idempotent publish, `first_published_at` set once. `blogs:publish-scheduled` (every minute) publishes due schedules and unpublishes posts whose `unpublish_at` passed. Only live published posts are ever public.
- **Editing safety:** optimistic locking (`version`, **409** on a stale save), append-only revisions (restore = new revision), per-editor autosave, audit trail, private editorial notes, slug history with redirects, signed time-limited previews.
- **Discovery:** hierarchical categories, flat tags, Blog-owned author profiles (co-authors with roles), collections, keyed placements (`blog.home.hero`, …), curated + fallback related posts, Persian-aware search, `newest/oldest/most_viewed/most_commented/popular` sorts, RSS feed, sitemap data, SEO fields with fallbacks + JSON-LD.
- **Shoppable articles:** link Catalog products (`featured/mentioned/recommended/comparison`); product data and prices are hydrated live through Catalog, never stored in Blog. Product click-through is tracked.
- **Comments** (`bdm-XXXXXX`, separate from product Reviews): many per reader, threaded replies (depth 3), moderation, approved-only public reads, reports, reactions, owned-media attachments.
- **Engagement:** idempotent likes and bookmarks, follow subscriptions (category/tag/author → in-app notification on first publication), deduplicated, bot-filtered view counting.
- **Permissions:** granular `blog.*` (e.g. `blog.post.publish`, `blog.comment.moderate`); admins hold all, customers hold `blog.comment.create`.

---

## API Overview

Base prefix: `/api/v1`

### Analytics — Admin (`auth:sanctum` + `analytics.view` required)

| Method | Endpoint | Description |
|---|---|---|
| `GET` | `/admin/analytics/dashboard` | High-level summary of gross/net revenue, order counts, top products, top categories, and customer metrics |
| `GET` | `/admin/analytics/sales` | Daily sales and revenue timeline. Optional query filters: `from` (`Y-m-d`), `to` (`Y-m-d`) |
| `GET` | `/admin/analytics/products` | Best-selling products and variants. Optional query filters: `from`, `to`, `category_id` |
| `GET` | `/admin/analytics/customers` | Paginated customer spending metrics. Optional query filters: `sort` (`total_spent`, `orders_count`, `average_order_value`), `direction` (`asc`, `desc`), `per_page`, `page` |
| `GET` | `/admin/analytics/delivery` | Delivery and driver performance stats. Optional query filters: `from`, `to`, `method`, `driver_id` |

### Media (`auth:sanctum` + permission required)

| Method | Endpoint | Permission | Description |
|---|---|---|---|
| `POST` | `/media` | `media.upload` | Upload a file; returns `{id, url, …}` |
| `DELETE` | `/media/{id}` | `media.delete` | Delete file and ledger record |

### Catalog — Public (no auth)

| Method | Endpoint | Description |
|---|---|---|
| `GET` | `/catalog/categories/roots` | Paginated list of active root categories |
| `GET` | `/catalog/categories/{id}` | Single category by ID |
| `GET` | `/catalog/categories/{categoryId}/products` | Paginated published products in a category |
| `GET` | `/catalog/products/{uuid}` | Single published product by its public UUID (with gallery + variants) |
| `GET` | `/catalog/products/slug/{slug}` | Product by URL slug |
| `GET` | `/catalog/variants/{variantId}` | Single variant by ID |
| `GET` | `/catalog/variants/sku/{sku}` | Variant by SKU |

### Catalog — Protected (`auth:sanctum` + catalog permission required)

| Method | Endpoint | Description |
|---|---|---|
| `GET` | `/catalog/products/admin` | Paginated products in **any** status (admin index) — filters: `status`, `category_id`, `min_price`, `max_price`, `search` (title/description/slug/SKU), `sort` (`cheapest`/`most_expensive`/`most_sold`) |
| `GET` | `/catalog/products/{uuid}/admin` | Product by UUID regardless of publish status |
| `POST` | `/catalog/categories` | Create category |
| `PATCH` | `/catalog/categories/{id}` | Update category |
| `DELETE` | `/catalog/categories/{id}` | Delete category |
| `POST` | `/catalog/products` | Create product |
| `PATCH` | `/catalog/products/{uuid}` | Update product |
| `DELETE` | `/catalog/products/{uuid}` | Delete product |
| `POST` | `/catalog/products/{uuid}/variants` | Add variant to product |
| `PATCH` | `/catalog/variants/{variantId}` | Update variant |
| `DELETE` | `/catalog/variants/{variantId}` | Delete variant |
| `GET` | `/catalog/liked-products` | Current customer's liked products (paginated) — self-service |
| `POST` / `DELETE` | `/catalog/products/{uuid}/like` | Like / unlike a product → `{ "liked": bool }` — self-service |
| `POST` / `DELETE` | `/catalog/variants/sku/{sku}/availability-notification` | Request / cancel a one-shot restock alert for a SKU → `{ "availability_notification_requested": bool }` — self-service |

### Inventory — Public (no auth)

| Method | Endpoint | Description |
|---|---|---|
| `GET` | `/inventory/sku/{sku}` | Single SKU stock summary |
| `POST` | `/inventory/batch` | Batch stock lookup by SKU array |

### Inventory — Protected (`auth:sanctum` + permission required)

| Method | Endpoint | Permission | Description |
|---|---|---|---|
| `POST` | `/inventory/adjust` | `inventory.stock.manage` | Adjust stock (restock, manual correction, etc.) |
| `GET` | `/inventory/sku/{sku}/ledger` | `inventory.ledger.view` | Paginated audit ledger for a SKU |

### Cart (guest or `auth:sanctum` — `cart.identify` middleware)

Send `X-Session-Id: <uuid>` for guest carts. Authenticated users use their Bearer token. If neither is present, a session UUID is auto-generated and returned as `X-Cart-Session-Id`.

| Method | Endpoint | Description |
|---|---|---|
| `GET` | `/cart` | Get current cart (with enriched item prices) |
| `POST` | `/cart/items` | Add item to cart (stock-validated) |
| `PATCH` | `/cart/items/{itemId}` | Update item quantity (stock-validated) |
| `DELETE` | `/cart/items/{itemId}` | Remove item from cart |
| `DELETE` | `/cart` | Clear entire cart |

### Orders (`auth:sanctum` + `order.create` required)

| Method | Endpoint | Description |
|---|---|---|
| `POST` | `/orders` | Place an order from the current cart |
| `GET` | `/orders` | List authenticated user's order history (paginated) |
| `POST` | `/orders/{order}/cancel` | Cancel your own pending order (releases stock) |

### Admin Orders (`auth:sanctum` + `order.view-admin` / `order.cancel-admin`)

View, search, and cancel only — order status transitions are owned by the Shipment module, so there is no status-change/create/edit endpoint here.

| Method | Endpoint | Description |
|---|---|---|
| `GET` | `/admin/orders` | Paginated all-orders list (filters: `status`, `order_id`, `user_id`, `date_from`, `date_to`); customer summary from `customer_snapshot` |
| `GET` | `/admin/orders/{order}` | Full order detail: customer/product snapshots, shipping, and live shipment status (via the Shipment contract) |
| `POST` | `/admin/orders/{order}/cancel` | Admin-cancel a pending order (releases inventory + slot hold; reuses the shared cancel primitive) |

Auto-generated interactive API docs are available at `/docs/api` when running locally (powered by Scramble).

---

### Notifications (`auth:sanctum` + `notification.*` required)

| Method | Endpoint | Permission | Description |
|---|---|---|---|
| `GET` | `/notifications` | `notification.view-own` | Caller's notifications, newest first, paginated |
| `POST` | `/notifications/{id}/read` | `notification.mark-read-own` | Mark own notification read (403 for another user's) |

### Admin Users (`auth:sanctum` + `profile.*` required)

| Method | Endpoint | Permission | Description |
|---|---|---|---|
| `GET` | `/admin/users` | `profile.view-any` | Paginated users; `?role=customer\|delivery\|admin` picks a cohort (e.g. drivers) |
| `POST` | `/admin/users` | `profile.create-any` (+ `profile.assign-delivery` for `role=delivery`) | Create a `customer` or `delivery` account — no password issued; the account signs in by OTP |
| `POST` | `/admin/users/{user}/delivery-role` | `profile.assign-delivery` | Make an existing account a delivery worker — additive, idempotent, phone required |

### Admin Roles & Permissions (`auth:sanctum` + `rbac.view` / `rbac.manage` required)

Role and permission administration: read the catalogue, then grant/revoke permissions on existing roles or assign/revoke existing roles on users. All mutations are additive and idempotent, and take effect on the next request. The `admin` role is protected — listable, never editable or assignable through the API.

| Method | Endpoint | Permission | Description |
|---|---|---|---|
| `GET` | `/admin/roles` | `rbac.view` | Paginated roles with `permissions_count` / `users_count` |
| `GET` | `/admin/roles/{role}` | `rbac.view` | One role by name + its full permission set (unknown → 404) |
| `GET` | `/admin/permissions` | `rbac.view` | Paginated seeded permission catalogue (`search`, `group` filters) |
| `POST` | `/admin/roles/{role}/permissions` | `rbac.manage` | Grant permissions (`{permissions: [...]}`) — additive, idempotent |
| `DELETE` | `/admin/roles/{role}/permissions` | `rbac.manage` | Revoke permissions (`{permissions: [...]}`) — idempotent |
| `POST` | `/admin/users/{user}/roles` | `rbac.manage` | Assign a role (`{role}`) — additive, idempotent |
| `DELETE` | `/admin/users/{user}/roles` | `rbac.manage` | Revoke a role (`{role}`) — idempotent |

### Delivery worker (`auth:sanctum` + `shipment.delivery.*-assigned` required)

Scoped to the caller's own assigned local deliveries; anything else is `404`, never `403`.

| Method | Endpoint | Permission | Description |
|---|---|---|---|
| `GET` | `/delivery/shipments` | `shipment.delivery.view-assigned` | My assigned deliveries (paginated, optional `status`) |
| `GET` | `/delivery/shipments/{publicCode}` | `shipment.delivery.view-assigned` | One assigned delivery: address + map pin, slot, customer contact |
| `POST` | `/delivery/shipments/{publicCode}/mark-delivered` | `shipment.delivery.complete-assigned` | Close the delivery with the customer's `code` (rate-limited; wrong code → 422) |

### Admin Shipments — delivery assignment (`auth:sanctum` + `shipment.delivery.*`)

| Method | Endpoint | Permission | Description |
|---|---|---|---|
| `POST` | `/admin/shipments/{publicCode}/assign-delivery` | `shipment.delivery.assign` | Assign/reassign a driver (local delivery only) |
| `POST` | `/admin/shipments/{publicCode}/resend-delivery-code` | `shipment.delivery.resend-code` | Issue a **new** handoff code and SMS it to the customer |
| `POST` | `/admin/shipments/{publicCode}/mark-delivered` | `shipment.delivery.complete` | Close a delivery; for local delivery the customer's `code` is still required |

### Blog — Public (no auth; a token is read optionally for `is_liked` / `is_bookmarked`)

| Method | Endpoint | Description |
|---|---|---|
| `GET` | `/blog` | Home: featured, latest, configured placements, category tree |
| `GET` | `/blog/posts` | Published posts — `search`, `category`, `tag`, `author`, `product_id`, `featured`, `published_from/to`, `sort` |
| `GET` | `/blog/posts/{slug}` | Detail by slug, exact `bdb-` code, or retired slug (with `redirect`) — HTML content, SEO, JSON-LD, related products |
| `GET` | `/blog/posts/{slug}/related` · `/comments` | Related posts · approved comment threads |
| `POST` | `/blog/posts/{slug}/views` · `/product-clicks` | Deduplicated view / product click-through tracking (202) |
| `GET` | `/blog/categories[/{slug}[/posts]]` · `/blog/tags[...]` · `/blog/authors[...]` | Discovery pages |
| `GET` | `/blog/collections[/{slug}]` · `/blog/placements/{key}` | Editorial curation |
| `GET` | `/blog/feed` · `/blog/sitemap` | RSS 2.0 · sitemap entries |

### Blog — Readers (`auth:sanctum`)

| Method | Endpoint | Description |
|---|---|---|
| `POST` | `/blog/posts/{slug}/comments` · `/blog/comments/{code}/replies` | Comment / reply (`blog.comment.create`, starts pending) |
| `PATCH`/`DELETE` | `/blog/comments/{code}` | Edit (author; back to pending) / delete (author or moderator) |
| `POST` | `/blog/comments/{code}/report` · `POST`/`DELETE /blog/comments/{code}/reactions` | Report · react (`like`/`helpful`) |
| `POST`/`DELETE` | `/blog/posts/{slug}/like` · `/bookmark` | Idempotent like / bookmark |
| `GET` | `/blog/bookmarks` | Own saved posts |
| `GET`/`POST` · `DELETE` | `/blog/subscriptions` · `/blog/subscriptions/{id}` | Follow categories / tags / authors |

### Blog — Admin (`auth:sanctum` + `blog.*` permission)

| Method | Endpoint | Permission |
|---|---|---|
| `GET`/`POST` · `GET`/`PATCH`/`DELETE` | `/admin/blog/posts` · `/admin/blog/posts/{id}` (+ `/restore`, `/activity`) | `blog.view-admin`, `blog.post.create`, `blog.post.update-own/any` (PATCH needs `version`), `blog.post.delete/restore` |
| `POST` | `/admin/blog/posts/{id}/{submit-review,return-to-draft,approve,schedule,publish,unpublish,archive}` | `blog.post.submit-review` / `approve` / `publish` / `archive` |
| `GET`/`POST` | `/admin/blog/posts/{id}/revisions[/{revision}[/restore]]`, `/notes[/{note}]`, `/autosave` (PUT), `/preview-link` | `blog.view-admin` / update / collaboration |
| CRUD | `/admin/blog/{categories,tags,authors,collections,placements}` | `blog.{category,tag,author,collection,placement}.manage` |
| `GET`/`POST`/`DELETE` | `/admin/blog/comments[/{id}/{approve,reject,spam,restore}]`, `/admin/blog/comment-reports[/{id}/{review,dismiss,action}]` | `blog.comment.view-admin` / `moderate` / `delete` |
| `GET` | `/admin/blog/analytics` · `/admin/analytics/blog` | `blog.analytics.view` · `analytics.view` |

### AI Review Generation Monitoring — Admin (`auth:sanctum` + `product-review-ai.manage`)

Monitoring, diagnostics and recovery for AI product-review generation runs across all products (AI review generation
only — not a generic queue monitor). Full reference: `API_DOCUMENTATION.html` → *Generation Monitoring*.

| Method | Endpoint | Permission |
|---|---|---|
| `GET` | `/admin/ai-reviews/generations` (filters `status`, `product_uuid`, `source_id`, `created_by`, `model`, `date_from`, `date_to`; `sort=newest\|oldest\|longest_duration`; `per_page` 1–100, default 20) | `product-review-ai.manage` |
| `GET` | `/admin/ai-reviews/generations/stats` (`date_from`, `date_to`, `product_uuid`) | `product-review-ai.manage` |
| `GET` | `/admin/ai-reviews/generations/{id}` | `product-review-ai.manage` |
| `GET` | `/admin/ai-reviews/generations/{id}/logs` (sanitized; `diagnostics=1` for redacted payloads) | `product-review-ai.manage` (+ `product-review-ai.view-logs` for diagnostics) |
| `POST` | `/admin/ai-reviews/generations/{id}/retry` → new linked run (202), 409 if not failed / already retried / not reproducible, 503 if it cannot be queued | `product-review-ai.manage` + `product-review-ai.retry` |

Execution status (`pending → processing → completed | failed`) is separate from draft moderation: a completed run has
produced drafts that still need approval. Run `php artisan db:seed --class="Modules\ProductReviewAI\Infrastructure\Persistence\Seeders\ProductReviewAIPermissionsSeeder"`
after deploying to create the two new elevated permissions (granted to `admin`).

---

## Getting Started

### Requirements

- PHP 8.2+
- Composer
- SQLite (default for local) or MySQL/PostgreSQL

### Install

```bash
git clone <repo-url> shop-api
cd shop-api
composer setup
```

The `composer setup` script installs dependencies, copies `.env.example` → `.env`, generates the app key, and runs migrations.

### Environment

Copy `.env.example` and configure your database and filesystem:

```bash
cp .env.example .env
php artisan key:generate
```

Key `.env` values:

```env
APP_URL=http://localhost:8000

DB_CONNECTION=sqlite
# DB_CONNECTION=mysql
# DB_HOST=127.0.0.1
# DB_DATABASE=shop_api

FILESYSTEM_DISK=public
```

Create the storage symlink:

```bash
php artisan storage:link
```

### Run

```bash
composer dev
```

This starts the Laravel dev server, queue worker, log tail, and Vite in parallel via concurrently.

Or individually:

```bash
php artisan serve
php artisan queue:listen
```

**Queue worker.** AI review generation (`GenerateProductAIReviewsJob`) is queued on the default connection
(`QUEUE_CONNECTION=database`) by the generate/regenerate/retry endpoints — nothing runs inside the HTTP request, so a
worker must be running (`composer dev` starts `queue:listen`; in production run `php artisan queue:work` under your process
manager). The job never retries automatically (`$tries = 1`); recover failed runs with the admin retry endpoint. Its timeout
is `PRODUCT_REVIEW_AI_JOB_TIMEOUT` (default 1200 s), so the connection's `retry_after` (`DB_QUEUE_RETRY_AFTER`, Laravel
default 90) must be set **higher** (e.g. 1500), otherwise a second worker receives the same job while the first is still
running (the run's atomic claim stops a second pipeline, but the delivery is wasted). A run that fails for a business
reason (source/AI error) is recorded on the generation and the job itself succeeds — it does not appear in `failed_jobs`.

---

## Scheduled Tasks & Cron

Several modules rely on Laravel's scheduler (defined in `routes/console.php`):

| Command | Frequency | Purpose |
|---|---|---|
| `orders:cancel-expired` | every minute | Cancel unpaid pending orders past the 15-min TTL and release their reservations |
| `payments:expire-stale` | every 5 minutes | Fail/settle stale payment attempts |
| `orders:sync-sales-counts` | hourly | Push best-seller tallies to Catalog |
| `reviews:sync-product-ratings` | hourly | Push rating summaries (approved + rated reviews) to Catalog |
| `shipment:generate-delivery-slots` | daily at 00:30 | Generate dated local-delivery sessions from the recurring working periods |
| `blogs:publish-scheduled` | every minute | Publish Blog posts whose scheduled time has come and unpublish posts whose `unpublish_at` passed (idempotent) |
| `ai-reviews:detect-stuck-generations` | every 5 minutes | Flag AI review generations stuck in `pending`/`processing`; conservatively fail provably abandoned runs (`PROCESSING_TIMEOUT`). Idempotent, multi-server safe. `--dry-run` reports without changing state |

These fire **only if Laravel's scheduler is itself driven by the system cron**. In production add this **single** cron entry (it runs `schedule:run` every minute; Laravel then decides which commands are due):

```cron
* * * * * cd /path/to/Shop_api && php artisan schedule:run >> /dev/null 2>&1
```

That one line is all that's needed — do **not** add a separate cron entry per command. The scheduler and the queue worker
are different processes: the scheduler runs commands such as `ai-reviews:detect-stuck-generations` on a clock, the worker
runs queued jobs such as the AI generations themselves — production needs both.

**Stuck AI generations.** Thresholds are env-backed (`PRODUCT_REVIEW_AI_PENDING_STUCK_AFTER` 900 s,
`PRODUCT_REVIEW_AI_INACTIVITY_STUCK_AFTER` 1200 s, `PRODUCT_REVIEW_AI_PROCESSING_TIMEOUT` 1800 s,
`PRODUCT_REVIEW_AI_AUTO_FAIL_ABANDONED` true). An old `pending` run is only reported, never failed. A `processing` run is
failed only when it started longer ago than the processing timeout *and* shows no activity, and only while the processing
timeout exceeds `PRODUCT_REVIEW_AI_JOB_TIMEOUT`. Run it by hand with `php artisan ai-reviews:detect-stuck-generations [--dry-run]`. Delivery-slot generation is idempotent and safe to run daily: it never duplicates existing slots, overwrites operator-modified slots, or reopens administratively closed slots, so a missed run simply catches up on the next tick.

**Generate slots manually / on demand** (e.g. first deploy, or to widen the horizon):

```bash
php artisan shipment:generate-delivery-slots            # uses config('shipment.delivery.generation_days'), default 30
php artisan shipment:generate-delivery-slots --days=60  # generate 60 days ahead

# Same generation over HTTP, for environments with no cron (admin token + shipment.slot.manage):
#   POST /api/v1/admin/shipment/delivery-slots/generate   {"days": 30}   // days optional, 1-90
```

Before slots can be generated you must seed the recurring templates in `delivery_working_periods` (weekday `0`=Sun … `6`=Sat, plus `starts_at`/`ends_at`), and optionally `delivery_schedule_exceptions` (`closed` / `custom_hours`) for holidays or special hours. Slot duration, capacity, booking horizon, and lead time are all tunable in `config/shipment.php` (env-backed).

**Local development** (Windows or no cron): run the scheduler in the foreground instead of a cron entry:

```bash
php artisan schedule:work
```

or invoke the generator directly with the command above.

---

### Admin Analytics (`auth:sanctum` + `analytics.view` required)

Read-only reporting and dashboard analytics aggregated via domain event projections with atomic idempotency deduplication.

| Method | Endpoint | Description |
|---|---|---|
| `GET` | `/admin/analytics/dashboard` | High-level summary metrics: gross/net revenue, paid orders, best-selling products/categories |
| `GET` | `/admin/analytics/sales` | Daily sales trends with optional `from` and `to` date filters |
| `GET` | `/admin/analytics/products` | Best-selling products and variants with optional date and `category_id` filter |
| `GET` | `/admin/analytics/customers` | Customer lifetime statistics (orders count, total spent, AOV) with pagination & sorting |
| `GET` | `/admin/analytics/delivery` | Delivery method & driver fulfillment metrics with exact weighted average delivery times |

---

## Testing

```bash
composer test
```

This clears config cache and runs the full PHPUnit suite against the in-memory SQLite database.

Tests are organized by module under `tests/Feature/`:

```
tests/
└── Feature/
    ├── Catalog/
    │   ├── CategoriesTest.php           # Category CRUD + validation
    │   ├── ProductsTest.php             # Product CRUD + status + gallery
    │   ├── ProductVariantsTest.php      # Variant CRUD + Cents Rule + is_default invariant
    │   └── CatalogAuthorizationTest.php # Auth matrix: 401 / 403 / public access
    ├── Identity/
    │   ├── AddressTest.php              # Address CRUD + ownership + admin override
    │   ├── ProfileTest.php             # Profile self-service + admin user management
    │   ├── AuthControllerTest.php       # OTP request/verify, token issuance, single-use replay
    │   └── RolePermissionTest.php       # Role and permission assignment
    ├── Media/
    │   ├── MediaManagerTest.php         # MediaManagerInterface contract tests
    │   └── MediaUploadTest.php          # Upload/delete endpoints + auth boundaries
    ├── Inventory/
    │   ├── InventoryTest.php            # Stock CRUD, reservation lifecycle, batch lookup
    │   └── InventoryAuthorizationTest.php # Auth matrix: 401 / 403 / public access
    ├── Cart/
    │   └── CartTest.php                 # Guest + auth carts, stock validation, isolation
    ├── Order/
    │   ├── OrderTest.php                # Checkout flow, customer/product snapshots + immutability, auto-cancel, TTL expiry, auth matrix
    │   └── AdminOrderTest.php           # Admin list/detail/cancel, permission matrix, no status-mutation endpoints
    └── Analytics/
        ├── AdminAnalyticsApiTest.php          # Admin reporting endpoints & payload schemas
        ├── AnalyticsAuthorizationTest.php     # 401/403/200 authorization boundary verification
        ├── AnalyticsEventIdempotencyTest.php  # Deduplication and retry safety via analytics_processed_events
        ├── DeliveryAnalyticsAccuracyTest.php  # Weighted delivery average accuracy verification
        ├── FinancialAnalyticsSafetyTest.php   # Revenue integrity & zero payment double-counting
        ├── OrderPaidAnalyticsTest.php         # Order paid sale aggregation & ancestor category propagation
        ├── OrderCancelledAnalyticsTest.php    # Order cancellation & refund handling
        ├── PaymentAnalyticsTest.php           # Gateway payment statistics
        └── ShipmentAnalyticsTest.php          # Delivery method and driver analytics
```

---

## Module Roadmap

| Module | Status |
|---|---|
| Identity | Complete |
| Media | Complete |
| Catalog | Complete |
| Inventory | Complete |
| Cart | Complete |
| Order | Complete |
| Payment | Complete |
| Shipment | Complete |
| Notification | Complete |
| Sms | Complete |
| Promotion | Complete |
| Analytics | Complete & Hardened |
| Review | Complete |
| Wishlist | Complete |
| Ticket | Complete |
| ProductReviewAI | Complete |
| Blog / CMS | Complete |

---

## License

MIT
