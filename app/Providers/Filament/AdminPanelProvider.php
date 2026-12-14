<?php

namespace App\Providers\Filament;

use App\Auth\SmsAuthentication;
use App\Filament\NavGroup;
use App\Filament\Pages\Auth\AdminLogin;
use App\Filament\Pages\Auth\EditProfile;
use App\Filament\Pages\Dashboard;
use App\Filament\Support\Brand;
use App\Filament\Support\UserIconAvatar;
use App\Http\Controllers\AdminNotificationController;
use App\Http\Middleware\EnforceSessionTimeout;
use App\Http\Middleware\SetAdminLocale;
use App\Livewire\AdminNotifications;
use Filament\Actions\Action;
use Filament\Auth\MultiFactor\Email\EmailAuthentication;
use Filament\FontProviders\LocalFontProvider;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Tables\Table;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    /** Table defaults shared by both panels (resources override them where they need to). */
    public function boot(): void
    {
        Table::configureUsing(fn (Table $table) => $table
            ->emptyStateIcon('heroicon-o-inbox')
            // "Nothing yet" and "nothing matches your search" are different answers.
            ->emptyStateHeading(fn (Table $table) => self::narrowed($table) ? __('admin.empty.no_results') : __('admin.empty.heading'))
            ->emptyStateDescription(fn (Table $table) => self::narrowed($table) ? __('admin.empty.no_results_hint') : __('admin.empty.description'))
            ->paginationPageOptions([10, 25, 50, 100])
            ->defaultPaginationPageOption(25)
            // Coming back to a list finds it as it was left: same search, filters and sort.
            ->persistSortInSession()
            ->striped());
    }

    /** A search or a filter is on: an empty table then means "no match", not "no records". */
    private static function narrowed(Table $table): bool
    {
        return $table->getLivewire()->hasTableSearch() || $table->getFilterIndicators() !== [];
    }

    public function panel(Panel $panel): Panel
    {
        $domain = config('farah.admin_domain');

        return $panel
            ->default()
            ->id('admin')
            // On a real server the dashboard has its own host (ADMIN_DOMAIN) and lives at its root.
            ->when($domain, fn (Panel $p) => $p->domain($domain)->path(''), fn (Panel $p) => $p->path('admin'))
            ->login(AdminLogin::class) // no "Remember me"; the typed password is not echoed back (AUTH-ADMIN-001/003)
            // "My account" in the user menu: the signed-in admin's own name, email and password.
            ->profile(EditProfile::class, isSimple: false)
            // Two-step login: each person switches on a code by SMS, by e-mail, or both, from "My account".
            ->multiFactorAuthentication([SmsAuthentication::make(), EmailAuthentication::make()->generateCodesUsing(SmsAuthentication::make()->generateCode(...))])
            // The bell: everything this person was notified about. New rows and the badge refresh every 15 s
            // without a reload; each row has an "Open" button to its record; Clear / × archive (AdminNotifications).
            ->databaseNotifications(livewireComponent: AdminNotifications::class, isLazy: false) // renders with the page: one Livewire request less
            ->databaseNotificationsPolling('15s')
            ->authenticatedRoutes(fn () => Route::get('notifications/{id}/open', [AdminNotificationController::class, 'open'])->name('notifications.open'))
            // Leaving a half-filled form asks first.
            ->unsavedChangesAlerts()
            // SPA navigation: pages swap in place (wire:navigate) instead of full reloads.
            ->spa()
            // The language switch changes <html dir/lang>, so it needs a full page load.
            ->spaUrlExceptions(['*/admin-locale/*'])
            ->brandName('فرة | Farah')
            ->brandLogo(fn () => view('filament.brand'))
            ->brandLogoHeight('2.5rem')
            ->favicon(asset('images/favicon.png'))
            ->colors([
                'primary' => Brand::PRIMARY,
                'gray' => Color::Zinc,
                'info' => Color::hex('#3D8BFF'),
                'warning' => Color::hex('#F59E0B'),
                'success' => Color::Emerald,
                'danger' => Color::Rose,
            ])
            ->font('Almarai', url: asset('fonts/almarai/almarai.css'), provider: LocalFontProvider::class) // self-hosted: no Google round trips
            ->defaultAvatarProvider(UserIconAvatar::class)
            ->sidebarCollapsibleOnDesktop()
            ->maxContentWidth('full')
            // Built with lazy labels: NavigationGroup::fromEnum() would translate once at boot,
            // before SetAdminLocale runs, freezing the group names in Arabic.
            ->navigationGroups(collect(NavGroup::cases())
                ->mapWithKeys(fn (NavGroup $group) => [$group->name => NavigationGroup::make()->label(fn () => $group->getLabel())->collapsible(false)])
                ->all())
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->pages([Dashboard::class])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            ->widgets([])
            ->userMenuItems([
                Action::make('switch_locale')
                    ->label(fn () => app()->getLocale() === 'ar' ? 'English' : 'العربية')
                    ->icon('heroicon-o-language')
                    ->url(fn () => route('admin.locale', app()->getLocale() === 'ar' ? 'en' : 'ar')),
            ])
            ->renderHook(PanelsRenderHook::HEAD_END, fn () => view('filament.head'))
            ->renderHook(PanelsRenderHook::USER_MENU_BEFORE, fn () => view('filament.theme-toggle'))
            ->renderHook(PanelsRenderHook::CONTENT_START, fn () => view('filament.scheduler-warning'))
            ->renderHook(PanelsRenderHook::SIMPLE_PAGE_END, fn () => view('filament.provider.auth-footer', ['showHome' => false]))
            ->globalSearchKeyBindings(['command+k', 'ctrl+k'])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                SetAdminLocale::class,
                AuthenticateSession::class,
                // Idle (30 min) and absolute (12 h) limits, checked on the server; background polling is not activity.
                EnforceSessionTimeout::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            // Only the locale needs to re-run on Livewire updates. Making the whole
            // session stack persistent restarts the session and logs the admin out.
            ->persistentMiddleware([SetAdminLocale::class, EnforceSessionTimeout::class])
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
