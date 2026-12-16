<?php

namespace App\Providers;

use App\Http\Middleware\CompressResponse;
use App\Models\Activity;
use App\Models\AuditLog;
use App\Models\Booking;
use App\Models\Category;
use App\Models\City;
use App\Models\CommissionRule;
use App\Models\Complaint;
use App\Models\Dispute;
use App\Models\HomeSection;
use App\Models\HomeSectionItem;
use App\Models\Order;
use App\Models\Page;
use App\Models\Plan;
use App\Models\Provider;
use App\Models\ProviderDocument;
use App\Models\ProviderSubscription;
use App\Models\RecommendationRule;
use App\Models\Refund;
use App\Models\Resource;
use App\Models\Review;
use App\Models\Sector;
use App\Models\SectorField;
use App\Models\SectorRequest;
use App\Models\Settlement;
use App\Models\User;
use App\Models\Venue;
use App\Services\Integrations\Contracts\AccountingClient;
use App\Services\Integrations\Contracts\PaymentGateway;
use App\Services\Integrations\Contracts\PushSender;
use App\Services\Integrations\Contracts\SmsSender;
use App\Services\Integrations\Drivers\FakePaymentGateway;
use App\Services\Integrations\Drivers\FcmPushSender;
use App\Services\Integrations\Drivers\LogPushSender;
use App\Services\Integrations\Drivers\LogSmsSender;
use App\Services\Integrations\Drivers\MoyasarPaymentGateway;
use App\Services\Integrations\Drivers\NullAccountingClient;
use App\Services\Integrations\Drivers\TaqnyatSmsSender;
use App\Services\OtpService;
use App\Support\LocalTime;
use App\Support\PhoneScanner;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Infolists\Components\TextEntry;
use Filament\Support\Facades\FilamentTimezone;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Spatie\Permission\Models\Role;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Integration drivers per config('farah.integrations.*.driver').
     * Add real implementations here (e.g. 'moyasar' => MoyasarGateway::class).
     */
    private const DRIVERS = [
        PaymentGateway::class => ['payment', ['fake' => FakePaymentGateway::class, 'moyasar' => MoyasarPaymentGateway::class]],
        SmsSender::class => ['sms', ['log' => LogSmsSender::class, 'taqnyat' => TaqnyatSmsSender::class]],
        AccountingClient::class => ['accounting', ['null' => NullAccountingClient::class]],
        PushSender::class => ['push', ['log' => LogPushSender::class, 'fcm' => FcmPushSender::class]],
    ];

    public function register(): void
    {
        foreach (self::DRIVERS as $contract => [$service, $drivers]) {
            $this->app->singleton($contract, function ($app) use ($service, $drivers) {
                $driver = config("farah.integrations.{$service}.driver");

                return $app->make($drivers[$driver] ?? throw new \InvalidArgumentException("Unknown {$service} driver [{$driver}]"));
            });
        }
    }

    public function boot(): void
    {
        Model::preventSilentlyDiscardingAttributes(! $this->app->isProduction());

        // Signed links to private files (documents, receipts, upload previews) carry the file path in the query:
        // /private-file?path=…&signature=…. The host drops the query string of any URL ending in a file
        // extension (.jpg, .pdf), so Laravel's default /storage/…/x.jpg?signature=… arrived unsigned → 403.
        Storage::disk('local')->buildTemporaryUrlsUsing(
            fn (string $path, \DateTimeInterface $expiration) => URL::temporarySignedRoute('files.private', $expiration, ['path' => $path])
        );

        Relation::enforceMorphMap([
            'user' => User::class,
            'provider' => Provider::class,
            'provider_document' => ProviderDocument::class,
            'sector' => Sector::class,
            'category' => Category::class,
            'sector_field' => SectorField::class,
            'sector_request' => SectorRequest::class,
            'venue' => Venue::class,
            'activity' => Activity::class,
            'resource' => \App\Models\Resource::class,
            'booking' => Booking::class,
            'order' => Order::class,
            'refund' => Refund::class,
            'settlement' => Settlement::class,
            'dispute' => Dispute::class,
            'complaint' => Complaint::class,
            'review' => Review::class,
            'commission_rule' => CommissionRule::class,
            'home_section' => HomeSection::class,
            'home_section_item' => HomeSectionItem::class,
            'page' => Page::class,
            'recommendation_rule' => RecommendationRule::class,
            'plan' => Plan::class,
            'provider_subscription' => ProviderSubscription::class,
            'city' => City::class,
            'role' => Role::class, // audit log of role / permission changes
        ]);

        // Super admins pass every permission check.
        Gate::before(fn (User $user) => $user->hasRole('super_admin') ? true : null);

        $this->harden();

        // The guest home feed is kept for three minutes; a change to what it shows starts a fresh copy at once.
        $freshHome = fn () => Cache::forever('api.home.rev', (string) hrtime(true));
        foreach ([HomeSection::class, HomeSectionItem::class] as $model) {
            $model::saved($freshHome);
            $model::deleted($freshHome);
        }
        Venue::updated(fn (Venue $venue) => $venue->wasChanged('status') ? $freshHome() : null);
        $this->recordSignIns();

        // An upload field's value is a path the browser sends back: without this a dashboard user could point their
        // record at another provider's file (a private document, someone else's logo) and read it or have it deleted.
        // Only the path the record already had, or a fresh upload, is accepted.
        FileUpload::configureUsing(fn (FileUpload $upload) => $upload->preventFilePathTampering()
            // Public pictures carry the website's address, and the dashboards live on another one: the browser refuses
            // to load them into the upload box. The same file is served here too, so the box gets its path alone.
            ->getUploadedFileUsing(function (FileUpload $component, string $file, string|array|null $storedFileNames): ?array {
                $info = $component->getUploadedFile($file, $storedFileNames);
                $base = rtrim((string) config('app.url'), '/').'/';
                if ($info && $component->getDiskName() === 'public' && str_starts_with((string) $info['url'], $base)) {
                    $info['url'] = '/'.substr($info['url'], strlen($base));
                }

                return $info;
            }));

        $this->showLocalTime();
        // Deleting a role (from the list or its page) leaves a trace; creating / changing one is logged by its pages.
        Role::deleted(fn (Role $role) => AuditLog::record('role.deleted', $role, ['name' => $role->name], []));
        $this->boundNumberFields();

        // Registered here so it runs after Livewire's own RequestHandled listener (script injection).
        Event::listen(RequestHandled::class, fn (RequestHandled $event) => CompressResponse::compress($event->request, $event->response));

        // Error pages with code and settings must never reach visitors, whatever .env says.
        if ($this->app->isProduction()) {
            config(['app.debug' => false]);
        }

        // Things a person does on purpose (book, pay, rate, complain): generous for a human, tight for a script.
        RateLimiter::for('actions', fn (Request $request) => Limit::perMinute(30)->by('actions:'.($request->user()?->id ?: $request->ip())));

        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(120)->by($request->user()?->id ?: $request->ip()));
        // Sign-in codes. Asking for a code and typing it are counted apart, and the per-address limits are wide:
        // mobile networks, malls and cafés put thousands of customers behind one address. What protects a number
        // is narrower and lives elsewhere: one code a minute and 5 codes per 15 minutes actually sent
        // (AuthController::requestOtp), and 5 guesses per code (OtpService::verify).
        RateLimiter::for('otp-request', fn (Request $request) => [
            Limit::perMinute(20)->by('otp-request-ip:'.$request->ip()),
            Limit::perHour(300)->by('otp-request-ip-hour:'.$request->ip()),
        ]);
        // Keyed on the normalised identifier, so "05..." / "+9665..." / "5..." share one budget of guesses.
        RateLimiter::for('otp-verify', fn (Request $request) => [
            Limit::perMinute(40)->by('otp-verify-ip:'.$request->ip()),
            Limit::perMinutes(15, 15)->by('otp-verify-id:'.OtpService::normalize(is_string($id = $request->input('identifier')) ? $id : '')),
        ]);
    }

    /**
     * Both dashboards show and accept times on the business clock (config farah.timezone, Asia/Riyadh);
     * the database and `app.timezone` stay UTC. One place for every table column, detail entry and
     * date-time picker, so no screen can forget it. (A plain date such as a document's expiry is stored
     * at 00:00 UTC and stays on the same day, the business clock being ahead of UTC.)
     */
    private function showLocalTime(): void
    {
        $timezone = fn (): string => LocalTime::timezone();

        FilamentTimezone::set($timezone); // DateTimePicker: shown in local time, saved back as UTC
        // An empty cell or line never shows as a blank: it says "none" (a column or entry may still set its own text).
        TextColumn::configureUsing(fn (TextColumn $column) => $column->timezone($timezone)->placeholder(fn () => __('admin.no_value')));
        TextEntry::configureUsing(fn (TextEntry $entry) => $entry->timezone($timezone)->placeholder(fn () => __('admin.no_value')));
        // Opening hours are wall-clock strings ("10:00"), not moments: they must not be shifted.
        TimePicker::configureUsing(fn (TimePicker $picker) => $picker->timezone(config('app.timezone')));
    }

    /**
     * Number fields whose column has a hard range get that range as a validation rule by default, so a typo
     * (-5 as an order, 99999999999 as a price) is answered with a message under the field, not a database error.
     * A resource that sets its own minValue / maxValue afterwards overrides this.
     */
    private function boundNumberFields(): void
    {
        TextInput::configureUsing(function (TextInput $input): void {
            match (true) {
                $input->getName() === 'sort_order' => $input->rule('integer')->minValue(0)->maxValue(65535),          // unsigned column
                in_array($input->getName(), ['price', 'amount', 'fixed_amount', 'refund_amount'], true) => $input->maxValue(99999999.99), // decimal(10,2)
                default => null,
            };
        });
    }

    /** Settings that must hold on a real server whatever the .env file says. */
    private function harden(): void
    {
        // New passwords on the dashboards: 8 characters or more with a capital and a small English letter,
        // a digit and a symbol (sign-up, profile, reset, team members).
        Password::defaults(fn () => Password::min(8)->mixedCase()->numbers()->symbols());

        if ($this->app->isProduction()) {
            URL::forceScheme('https');
            config(['session.secure' => true, 'session.http_only' => true, 'session.same_site' => config('session.same_site') ?: 'lax']);
        }

        // Queries slow enough for a person to notice are written to the log with their SQL.
        DB::listen(function ($query) {
            if ($query->time >= 500) {
                Log::warning('Slow query', ['ms' => round($query->time), 'sql' => $query->sql, 'connection' => $query->connectionName]);
            }
        });
    }

    /** Dashboard sign-ins, failures and lockouts go to the audit log; a phone scanner link dies with the session. */
    private function recordSignIns(): void
    {
        $panel = fn (?string $guard) => in_array($guard, ['web', 'provider'], true);

        Event::listen(Login::class, function (Login $event) use ($panel) {
            if ($panel($event->guard)) {
                AuditLog::record('auth.login', $event->user instanceof Model ? $event->user : null, [], ['guard' => $event->guard]);
                if ($event->user instanceof User) {
                    $event->user->forceFill(['last_login_at' => now()])->saveQuietly();
                }
            }
        });
        Event::listen(Failed::class, function (Failed $event) use ($panel) {
            if ($panel($event->guard)) {
                AuditLog::record('auth.failed', $event->user instanceof Model ? $event->user : null, [], ['guard' => $event->guard, 'email' => Str::limit((string) ($event->credentials['email'] ?? ''), 120)]);
            }
        });
        Event::listen(Lockout::class, fn (Lockout $event) => AuditLog::record('auth.lockout', null, [], ['email' => Str::limit((string) $event->request->input('email', $event->request->input('data.email', '')), 120)]));
        Event::listen(Logout::class, fn () => PhoneScanner::disconnect(session('farah.phone_scan')));
    }
}
