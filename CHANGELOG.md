# Changelog

Notable changes to the Farah back end and dashboards. Newest first.

## Unreleased

### App home page (16 Dec 2026)
- Top banner: premium stores only (nearest first); with none, the best rated and most booked stores. Admin slides that open a store no longer show there once there are stores to show.
- "Featured places" and "Featured providers": paying stores first (premium, then professional), then those marked by an admin, then the best rated.
- "Featured providers" lists only those near the customer, measured to their nearest store.
- "Suggested for you": what the customer booked (more for each time), marked as favourite, or has within 5 km weighs most; with a position, only places near it.
- Search and activity lists: premium, then professional, then the rest, nearest first inside each. With a position a paying store counts only within the home radius (75 km).

### Store dashboard (16 Dec 2026)
- The IBAN certificate shows in the bank details with its state and a button to open it; saving twice no longer deletes the file; an approved one is not offered for replacement.
- My profile (both dashboards): tabs for details, password and two-step login. One choice of where codes go (e-mail, SMS or both); a code is needed to change the e-mail, mobile, password or code settings, and a new e-mail or mobile confirms a code of its own.
- My profile page redesigned: cards for details, password and two-step login, and the side menu shows there too.
- Account statement moved after settlements; the finance group is gone.
- The orders page is now called "Payments" (المدفوعات): one row per payment, while "Bookings" has one row per appointment.
- Sidebar ordered by importance: daily work (bookings, payments, settlements) first, then the store with the business details and plan, finance, and the records and team last.
- Fixed: an activity whose category the admin had switched off could not be saved. A type without categories shows "No category" and the activity is not saved.
- Removed the read-only "Activity types" page: adding an activity already lists every type and sends a new one for review.

### Payment result page (16 Dec 2026)
- Redesigned in Cairo; after a plan payment it shows the plan and its end date. Admins get a bell alert when a store pays a plan.

### Website (16 Dec 2026)
- A signed-in store owner sees "Dashboard" instead of sign in / sign up. Google Play button links to the app.

### Plans: choose and pay (16 Dec 2026)
- "My plan" redesigned: one line for the current plan, the plans side by side, one "Subscribe and pay" button that
  opens the payment page. The payment starts the plan; no request, no admin activation (`SubscriptionService::buy`).
- Admin: activate / reject, the badge and the dashboard card of plan requests removed; "give a plan" and "stop" stay.

### Money and booking safety (16 Dec 2026)
- Wallet payments count as paid in the transaction that takes the money; a broken-off payment is finished, never taken twice.
- `farah:finish-payments` (every minute): a paid order left unconfirmed is confirmed, or refunded if the table is gone;
  finance is told when that fails. An order whose money was taken is never closed as unpaid.
- Booking transactions read committed rows, so overlapping times on two different grids can no longer both be booked.
- Index `payments(status, paid_at)`.

### Code cleanup (16 Dec 2026, no change in behaviour)
- One date filter for the ledger, settlements, audit and integration logs (`App\Filament\Support\CreatedBetween`).
- Review and closed-checkout statuses use their constants; unused provider texts and colour aliases removed.

### QA report of 6 Nov 2026 (answer: `docs/Farah_QA_Response_2026-11-06.html` in the project folder)
- BUG-ADM-001: the proxy's `X-Forwarded-*` headers are trusted (signed https links failed with 403 behind
  the host's proxy); dashboards open documents and receipts through `/files/...`, checked per request.
- FARAH-DATA-001: `ArabicText` rule on Arabic provider and store names (web and API).
- FARAH-WF-003: approval needs an approved commercial register, plus a licence for activity types that
  require one; the onboarding checklist shows them.
- BUG-ADM-004: sign-up is a 3-step wizard, bank details left sign-up, providers confirm their e-mail.
- BUG-ADM-005: approved providers pay a waiting plan online (`SubscriptionService::checkout`, web "Pay now",
  `POST /provider/subscription/pending/pay`); only the signed webhook activates it. Renewal starts when the
  running period ends; `farah:plan-reminders` warns 3 days before the end.
- The scheduler drains the mail queue every minute (`QUEUE_FROM_SCHEDULER`); mail goes through Resend SMTP.
- Signed private-file links carry the path in the query (`/private-file?path=…`): the host drops the query
  string of URLs ending in a file extension, which was the real cause of BUG-ADM-001.

### Speed (measured on the test server, 6 Nov 2026)
- Landing: only the first app-tour screen loads with the page; the rest follow after `load` (4.1 s → 1.7 s).
- Almarai and IBM Plex Sans Arabic are self-hosted (`public/fonts`); no request leaves the site any more.
- Dashboard avatar is a local initials SVG (`InitialsAvatar`), not ui-avatars.com (which also got the name).
- The notifications bell renders with the page (`databaseNotifications(isLazy: false)`): one request less.
- Test server uses `QUEUE_CONNECTION=deferred`: e-mails go out right after the response, no cron needed.

### Security
- Public pages send a full Content-Security-Policy with a per-request script nonce; dashboards get a
  policy Filament can run under. The QR reader is served from `public/assets` instead of a CDN.
- Updated `livewire/livewire` and `symfony/mime` for published advisories.
- Dashboard sales figures need the reports permission or `orders.manage`.

### Changed
- `ReportService` split into traits under `app/Services/Reports`, with the same public methods.

### Added
- Provider plans (packages), checked by the server. Admin → Finance → "Plans" (name, price, length,
  features; one plan can be the free plan) and "Plan subscriptions" (activate a request once paid and the
  provider is approved, give a plan, stop one); permission `plans`. Every provider is on the free plan
  while no paid plan runs. Features: top of search, featured on the home page, number of activities (the
  free plan sets the allowance, a paid plan only raises it); a paid feature can last fewer days than the
  subscription and stops on its own date. Activating a plan replaces the running one. Providers see
  "My plan" from sign-up on (also a step in the onboarding checklist) and can ask for a paid plan before
  approval. The plan can be chosen before the account exists: the website lists the plans (#plans, each
  with a link to `/provider/register?plan=ID`) and the sign-up form starts with the plan choice; a paid
  choice becomes a pending request; API `GET /provider/plans`, `GET/POST /provider/subscription`, `DELETE /provider/subscription/pending`.
- Farah wallet: a customer balance fed only by refunds, compensation and rewards. It cannot be topped
  up. It pays a pending order when it covers the whole amount (`POST /orders/{id}/pay-wallet`,
  `GET /wallet`); an order is never split between the wallet and a card. Admins add compensation or a
  reward from the customer's page, a complaint, or the new "Customer wallets" page (permission `wallet`).
- Complaints in the customer app: "Complaints and support" in the account, a complaint can be raised
  from an order, and the team's replies from the admin dashboard show as a conversation in the app.
- Provider sign-up asks for a Google Maps link to the place (required) and a website (optional).
- Invoices: every paid order gets an invoice number in sequence (`INV-2026-000001`). The customer app
  lists them under "My tax invoices" (`GET /invoices`, `GET /invoices/{order}`) with the ZATCA
  phase-one QR code and a PDF behind a signed 15-minute link. A provider without a VAT number gets
  a plain invoice with no VAT.
- Two-step login for both dashboards: each person switches on a code by SMS, by e-mail, or both in
  "My account", which also gained the mobile number field. Replaces the authenticator-app option.
- Rating flow: customers rate a visit once it has started; the provider is told about a new rating
  and the customer about the provider's reply. A "rate your visit" request goes out a few minutes
  after the booked time ends (`farah:complete-bookings`, every five minutes).
- Push notifications through Firebase Cloud Messaging (`PUSH_DRIVER=fcm`); `log` remains the default.
- Notification bell in the admin and provider dashboards. Admins are told about providers awaiting
  approval, refund requests and new complaints.
- Phone as the check-in scanner: the provider links a phone from the check-in page by QR.
- Activity type "Majlis games" (baloot, jakaroo, carrom, foosball, dominoes); Saudi demo data.
- `farah:doctor` (deployment readiness check) and `farah:prune` (daily housekeeping).
- `X-Request-Id` on every response and log line; slow queries (500 ms and over) are logged.
- ETag / `304 Not Modified` on the cached public lists (home feed, cities, activity types).
- Static analysis (Larastan level 1, no ignore list), Pint rules, CI workflow, generated
  `@property` documentation on every model.

### Changed
- Provider panel: the booking length of a game now offers 15, 20, 30, 45, 60, 90, 120, 180 and 240 minutes
  (was 30 to 120), with plain names and the customer price of the chosen length under the field.
- Approved refunds are added to the customer's Farah wallet at once instead of going back to the card.
  A payment taken by mistake (slot gone after payment, paid twice) still returns the way it was paid.
- One store per provider; a new activity on a published store is reviewed before it goes live.
- Provider documents and payout receipts moved to private storage behind signed links.
- Sign-in codes are six digits. Card photos are served as small WebP versions.
- A rating is accepted only after the booking has started or the customer was checked in.
- Dashboard tables remember their search, filters and sort; forms warn before unsaved changes are lost.
- Provider dashboard wording: "store" instead of "place"; one-store providers no longer see a store column.

### Security
- Duplicate-request protection on the API; approvals, rejections and suspensions act once.
- Search text is escaped before `LIKE`; uploads no longer accept SVG; media links must be HTTPS.
- Security headers, CORS allow-list, forced HTTPS and secure cookies in production, action rate limits.
- Dashboard sign-ins, failures and lockouts are written to the audit log.
- Dashboard uploads wait on the private disk (not `public/storage`) until saved, so a provider
  document is never reachable from the web on its way in.
- Production deployment guide (`docs/DEPLOY.md`); `.env.example` now lists every key with production
  defaults. Daily scheduled jobs are set in Saudi time (prune 03:30, settlements 05:00, document
  warnings 08:00).
- Unused Vite/Tailwind starter files and two unused logo images removed.

### Removed
- Cancelling an order: the app buttons, `POST /orders/{id}/cancel`, the admin "cancel unpaid order"
  action and the cancellation-window setting. An unpaid order is released when its payment window ends.
- The "individual" provider type: providers are establishments with a commercial registration.
- Wathq verification (code, configuration and database columns).
