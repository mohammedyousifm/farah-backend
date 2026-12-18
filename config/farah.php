<?php

return [
    'currency' => 'SAR',

    /*
     * The legal entity that runs the platform (commercial register and ZATCA certificates, 2026-11).
     * Shown in the website footer and as the issuing platform on invoices.
     */
    'company' => [
        'name_ar' => env('COMPANY_NAME_AR', 'شركة فرة ترفيه'),
        'name_en' => env('COMPANY_NAME_EN', 'Farah Tarfiyah Company'),
        'type_ar' => 'شركة ذات مسؤولية محدودة',
        'type_en' => 'Limited Liability Company',
        'cr_number' => env('COMPANY_CR_NUMBER', '7055573906'),       // also the unified national number
        'vat_number' => env('COMPANY_VAT_NUMBER', '315159859900003'), // VAT registration effective 2026-12-01
        'address_ar' => env('COMPANY_ADDRESS_AR', 'الرياض، حي الملقا، الإمام سعود بن فيصل، 13522'),
        'address_en' => env('COMPANY_ADDRESS_EN', 'Imam Saud bin Faisal Rd, Al Malqa, Riyadh 13522'),
    ],

    // The scheduler (one cron line) also sends queued mail every minute. Turn off on a server with its own worker.
    'queue_from_scheduler' => (bool) env('QUEUE_FROM_SCHEDULER', true),

    // Working hours and time slots are wall-clock times in this timezone; the database stores UTC.
    'timezone' => env('FARAH_TIMEZONE', 'Asia/Riyadh'),

    // Arrival check-in: a booking can be checked in from this many minutes before it starts until it ends,
    // and a check-in made by mistake can be undone for a short while.
    'checkin' => [
        'early_minutes' => (int) env('CHECKIN_EARLY_MINUTES', 120),
        'undo_minutes' => (int) env('CHECKIN_UNDO_MINUTES', 30),
    ],

    /*
     * Default values for settings editable from Admin → Settings.
     * Setting::get('key') falls back to these.
     */
    'defaults' => [
        'vat_rate' => 15,                 // percent, prices are VAT-inclusive
        'prices_include_vat' => true,
        'order_payment_timeout_minutes' => 15,
        'settlement_hold_days' => 3,      // days after the booking ends before funds become available
        'settlement_cycle' => 'weekly',   // weekly | biweekly | monthly
        'settlement_min_amount' => 100,   // SAR, below this nothing is paid out
        'required_document_types' => 'none', // comma-separated DocumentType values; 'none' = nothing required (the register number is typed at sign-up)
        'max_bookings_per_order' => 4,   // resources a customer can book in one checkout
        'max_pending_orders_per_customer' => 3, // unpaid orders one customer may hold at the same time (0 = no limit)
        'wallet_daily_grant_per_customer' => 1000, // SAR an admin team may add to one customer's wallet per day
        'wallet_daily_grant_per_staff' => 3000,    // SAR one staff member may add to wallets per day
        'ledger_adjustment_max' => 5000,           // SAR, largest single manual ledger adjustment (either sign)
        'settlement_two_person' => false,          // true: who created/approved a settlement cannot approve/pay it
        'support_phone' => '+966500000000',
        'support_whatsapp' => '', // empty: WhatsApp uses the support phone
        'support_email' => 'support@farah.sa',
        'platform_name_ar' => 'فرة',
        'platform_name_en' => 'Farah',
        'maintenance_mode' => false,
        // on: a new release in the stores becomes the oldest version accepted (StoreReleases); versions live in app_versions
        'force_update' => false,
    ],

    /*
    | The app's ids in the two stores, read hourly by farah:store-releases to note the live version.
    */
    'stores' => [
        'follow' => (bool) env('STORES_FOLLOW', true),
        'android_id' => env('STORE_ANDROID_ID', 'sa.farah.farah_app'),
        'ios_bundle' => env('STORE_IOS_BUNDLE', 'sa.farah.farahApp'),
        'ios_id' => env('STORE_IOS_ID', '6846750809'),
    ],

    /*
     * Admin RBAC (spatie/laravel-permission, guard "web").
     * Each module gets "<module>.view" and "<module>.manage".
     * super_admin bypasses all checks via Gate::before.
     */
    'admin_modules' => [
        'dashboard', 'users', 'admins', 'providers', 'documents', 'sectors', 'venues',
        'orders', 'refunds', 'disputes', 'settlements', 'commissions', 'ledger', 'wallet',
        'plans', 'reviews', 'complaints', 'content', 'notifications', 'reports',
        'settings', 'audit_logs', 'integrations',
    ],

    'admin_roles' => [
        'super_admin' => '*',
        // Each role: what its daily work needs, and nothing beyond it. A provider's bank details (IBAN) are changed
        // only by someone who may manage settlements (finance, super admin) — see ProviderResource::canEditBank().
        // Existing installs get additions through a data migration (the seeder only runs on a fresh database).
        'operations' => ['dashboard', 'providers', 'documents', 'sectors', 'venues', 'users', 'reviews', 'complaints.view', 'orders.view', 'audit_logs.view', 'integrations.view'],
        'finance' => ['dashboard', 'orders', 'refunds', 'disputes', 'settlements', 'commissions', 'ledger', 'wallet', 'plans', 'reports', 'providers.view', 'users.view', 'venues.view'],
        'content' => ['dashboard', 'content', 'notifications', 'venues.view', 'sectors.view', 'reviews.view', 'users.view'],
        'support' => ['dashboard', 'complaints', 'reviews', 'disputes', 'orders.view', 'users', 'venues.view', 'providers.view', 'refunds.view', 'wallet'],
    ],

    // The customer wallet: refunds, compensation and rewards only (no top-up).
    'wallet' => [
        'max_grant' => (float) env('WALLET_MAX_GRANT', 1000), // most an admin can add in one go, SAR
    ],

    'otp' => [
        'ttl_minutes' => (int) env('OTP_TTL_MINUTES', 5),
        'length' => (int) env('OTP_LENGTH', 6), // digits in a real code
        'max_attempts' => 5,
        'resend_seconds' => 60,
        // At most this many codes are sent to one number / e-mail within the window (SMS cost, harassment).
        'max_sends' => 5,
        'sends_window_minutes' => 15,
        // Fixed code accepted ONLY in local/testing so the mobile team can log in without SMS.
        // Any other environment (staging, production, ...) requires the real code.
        'dev_code' => in_array(env('APP_ENV'), ['local', 'testing'], true) ? env('OTP_DEV_CODE', '1234') : null,
        // The app stores' reviewer cannot receive an SMS: this ONE number signs in with this fixed code and
        // is never sent a message. Both empty = off. Give the pair to Google Play / App Store review only.
        'review_phone' => env('OTP_REVIEW_PHONE'),
        'review_code' => env('OTP_REVIEW_CODE'),
    ],

    'api' => [
        // Sanctum personal access tokens issued to the mobile app expire after this many days.
        'token_ttl_days' => (int) env('API_TOKEN_TTL_DAYS', 90),
        // Upper bound for ?per_page on paginated endpoints.
        'max_per_page' => 50,
        // The same action sent twice within this many seconds runs once (double tap, retry). 0 turns it off.
        'dedupe_seconds' => (int) env('API_DEDUPE_SECONDS', 5),
        // With the customer's position, the home rows list venues within this distance (km), each row in its own order.
        'home_radius_km' => (int) env('HOME_RADIUS_KM', 75),
    ],

    // Dashboards also send the stricter target policy (no 'unsafe-inline') as Report-Only; reports go to logs/csp-*.log.
    'csp' => ['report_only' => (bool) env('CSP_REPORT_ONLY', true)],

    // The admin dashboard on its own host (e.g. admin.farah.com.sa, served from "/"). Empty = at /admin on the main site.
    'admin_domain' => env('ADMIN_DOMAIN') ?: null,

    // Admin panel session limits, enforced on the server (EnforceSessionTimeout). Background polling is not activity.
    'admin_session' => [
        'idle_minutes' => (int) env('ADMIN_IDLE_MINUTES', 30),
        'absolute_minutes' => (int) env('ADMIN_SESSION_MAX_MINUTES', 720),
    ],

    // Provider panel: signed out after 2 idle hours, and in any case 7 days after sign-in.
    'provider_session' => [
        'idle_minutes' => (int) env('PROVIDER_IDLE_MINUTES', 120),
        'absolute_minutes' => (int) env('PROVIDER_SESSION_MAX_MINUTES', 10080),
    ],

    'integrations' => [
        'payment' => [
            'driver' => env('PAYMENT_DRIVER', 'fake'),
            'webhook_secret' => env('PAYMENT_WEBHOOK_SECRET'),
            // PAYMENT_DRIVER=moyasar. sk_test_… keeps it in Moyasar's test mode; sk_live_… takes real money.
            'moyasar' => [
                'secret_key' => env('MOYASAR_SECRET_KEY'),
                'base_url' => env('MOYASAR_BASE_URL', 'https://api.moyasar.com/v1'),
            ],
        ],
        // 'log' writes texts to the log; 'taqnyat' sends them (SMS_TOKEN in .env only; sender exactly as registered).
        'sms' => ['driver' => env('SMS_DRIVER', 'log'), 'sender' => env('SMS_SENDER', 'Farahksa'), 'token' => env('SMS_TOKEN')],
        'accounting' => ['driver' => env('ACCOUNTING_DRIVER', 'null')],
        // 'log' writes pushes to the log; 'fcm' sends them through Firebase using the service-account file.
        'push' => ['driver' => env('PUSH_DRIVER', 'log'), 'credentials' => env('FIREBASE_CREDENTIALS')],
        // Integration Logs may offer "open link" only for https URLs on these hosts (plus APP_URL's own host).
        // Comma-separated, e.g. the live payment gateway's checkout host once one is chosen.
        'link_hosts' => array_values(array_filter(array_map('trim', explode(',', (string) env('INTEGRATION_LINK_HOSTS', ''))))),
    ],

    /*
     * Refund percentages by policy, keyed by "hours before the booking starts" thresholds.
     * The first threshold the booking satisfies wins.
     */
    'refund_policies' => [
        'flexible' => [24 => 100, 0 => 50],
        'moderate' => [72 => 100, 24 => 50, 0 => 0],
        'strict' => [168 => 50, 0 => 0],
        'none' => [0 => 0],
    ],
];
