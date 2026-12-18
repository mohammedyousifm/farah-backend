<?php

use App\Models\Setting;
use App\Models\WebhookEvent;
use App\Services\CampaignService;
use App\Services\Integrations\Drivers\MoyasarPaymentGateway;
use App\Services\OrderService;
use App\Services\PaymentService;
use App\Services\SettlementService;
use App\Services\SubscriptionInvoiceService;
use App\Services\SubscriptionService;
use App\Support\SchedulerHeartbeat;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------------
| Farah scheduled jobs
|--------------------------------------------------------------------------
| Production cron:  * * * * * php /path/to/artisan schedule:run
*/

Artisan::command('farah:expire-orders', function (OrderService $orders, PaymentService $payments) {
    $this->info('Expired '.$orders->expireStale().' unpaid orders, closed '.$payments->closeAbandoned().' abandoned checkouts.');
})->purpose('Release seats of unpaid orders whose payment window passed');

Artisan::command('farah:finish-payments', function (PaymentService $payments) {
    $this->info('Finished '.$payments->finishPaid().' payments whose order was left unconfirmed.');
    $this->info('Issued '.app(SubscriptionInvoiceService::class)->issueMissing().' missing plan invoices.');
})->purpose('Confirm, or refund, orders whose money was taken but whose confirmation broke off');

Artisan::command('farah:complete-bookings', function (OrderService $orders) {
    $o = $orders->completeFinished();
    $asked = $orders->promptReviews();
    $this->info("Completed {$o} orders, asked {$asked} customers to rate their visit.");
})->purpose('Mark bookings whose time passed, and their orders, as completed');

Artisan::command('farah:plan-reminders', function (SubscriptionService $subscriptions) {
    $this->info('Told '.$subscriptions->remindExpiring().' owners their plan ends soon, '.$subscriptions->notifyEnded().' that it has ended.');
})->purpose('Tell providers 3 days before a paid plan ends');

Artisan::command('farah:moyasar-webhook {--list : Show the webhooks registered at Moyasar and change nothing}', function () {
    $key = (string) config('farah.integrations.payment.moyasar.secret_key');
    $secret = (string) config('farah.integrations.payment.webhook_secret');
    if ($key === '' || $secret === '' || $secret === 'change-me') {
        $this->error('Set MOYASAR_SECRET_KEY and a long random PAYMENT_WEBHOOK_SECRET first.');

        return 1;
    }

    $moyasar = fn () => Http::baseUrl(rtrim((string) config('farah.integrations.payment.moyasar.base_url'), '/'))
        ->withBasicAuth($key, '')->acceptJson()->asJson()->timeout(20);
    $url = route('api.v1.payments.webhook');

    $listed = (array) $moyasar()->get('webhooks')->throw()->json();
    $existing = collect($listed['webhooks'] ?? $listed)->filter(fn ($w) => is_array($w));
    if ($this->option('list')) {
        $this->table(['id', 'url', 'verified', 'events'], $existing->map(fn ($w) => [$w['id'] ?? '', $w['url'] ?? '', ($w['verified'] ?? false) ? 'yes' : 'no', implode(', ', $w['events'] ?? [])])->all());

        return 0;
    }
    if ($existing->contains(fn ($w) => ($w['url'] ?? null) === $url)) {
        $this->info("Already registered: {$url}");

        return 0;
    }

    $since = now();
    $webhook = $moyasar()->post('webhooks', [
        'http_method' => 'post', 'url' => $url, 'shared_secret' => $secret, 'events' => MoyasarPaymentGateway::EVENTS,
    ])->throw()->json();
    $this->info("Registered {$url} (id {$webhook['id']}).");

    if ($webhook['verified'] ?? false) {
        return 0;
    }

    // Moyasar sends a 6-digit code to the new address; it lands in webhook_events like any other event.
    $this->line('Waiting for the verification code from Moyasar…');
    for ($i = 0; $i < 30; $i++) {
        $code = WebhookEvent::where('type', 'webhook_verification')->where('created_at', '>=', $since)->latest('id')->first()?->payload['data']['verification_code'] ?? null;
        if ($code) {
            $moyasar()->post("webhooks/{$webhook['id']}/verify", ['code' => (string) $code])->throw();
            $this->info('Verified. Moyasar will now send payment events.');

            return 0;
        }
        sleep(2);
    }
    $this->error('No verification code arrived. Check that the address is reachable over HTTPS, then verify it from the Moyasar dashboard.');

    return 1;
})->purpose('Register the payment webhook of this server at Moyasar and verify it');

Artisan::command('farah:generate-settlements {--force : Ignore the configured cycle day}', function (SettlementService $settlements) {
    $cycle = Setting::get('settlement_cycle');
    $due = match ($cycle) {
        'monthly' => now()->day === 1,
        'biweekly' => now()->isSunday() && now()->weekOfYear % 2 === 0,
        default => now()->isSunday(),
    };

    if (! $due && ! $this->option('force')) {
        $this->info("Not a {$cycle} settlement day.");

        return;
    }

    [$created, $skipped] = $settlements->generateAll(now()->subDay());
    $this->info("Created {$created} settlements ({$skipped} providers skipped).");
})->purpose('Group available provider balances into settlements for approval');

Artisan::command('farah:send-campaigns', function (CampaignService $campaigns) {
    $this->info('Sent '.$campaigns->sendDue().' scheduled campaigns.');
})->purpose('Send scheduled push campaigns that are due');

/*
 * Every job is idempotent (safe to re-run) and protected against overlapping runs:
 *  - expire-orders: row-locks each order, skips ones paid meanwhile;
 *  - finish-payments: goes through markPaid() and confirm(), which lock and skip what is already done;
 *  - complete-bookings: plain status transitions; the rating request is claimed per order (review_prompted_at);
 *  - generate-settlements: only unsettled entries are taken, provider row locked per run;
 *  - send-campaigns: each campaign is claimed under a row lock before sending.
 */
Schedule::command('farah:expire-orders')->everyMinute()->withoutOverlapping();
Schedule::command('farah:finish-payments')->everyMinute()->withoutOverlapping();
Schedule::command('farah:send-campaigns')->everyMinute()->withoutOverlapping();
Schedule::command('farah:complete-bookings')->everyFiveMinutes()->withoutOverlapping();
// Queued mail and notifications (password reset links, provider e-mails). Shared hosting has no long-running
// worker, so the one cron line drains the queue every minute; a server with its own worker can set
// QUEUE_FROM_SCHEDULER=false.
if (config('farah.queue_from_scheduler')) {
    Schedule::command('queue:work --stop-when-empty --max-time=50 --tries=3')->everyMinute()->withoutOverlapping()->name('farah:queue');
}
// Proof the scheduler is alive: "farah:doctor" and the admin dashboard warn when this goes stale.
Schedule::call(fn () => Cache::put(SchedulerHeartbeat::KEY, now()->timestamp, now()->addDay()))->everyMinute()->name('farah:heartbeat');

/*
 * Daily jobs are set in Saudi time (the app itself runs in UTC). All three run after 03:00 Riyadh,
 * when the UTC date and the Saudi date are the same day, so "is today Sunday / the 1st" in the
 * settlement job means the same thing in both. Keep any new daily job after 03:00 for the same reason.
 */
$saudi = config('farah.timezone');
Schedule::command('farah:prune')->dailyAt('03:30')->timezone($saudi)->withoutOverlapping();
Schedule::command('farah:generate-settlements')->dailyAt('05:00')->timezone($saudi)->withoutOverlapping(); // = 02:00 UTC, as before
Schedule::command('farah:plan-reminders')->dailyAt('09:00')->timezone($saudi)->withoutOverlapping();
// The versions live in the two stores; raises the required minimum only while the forced update is on (StoreReleases).
Schedule::command('farah:store-releases')->hourly()->withoutOverlapping(10);
