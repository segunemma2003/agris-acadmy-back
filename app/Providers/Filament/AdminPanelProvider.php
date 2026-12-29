<?php

namespace App\Providers\Filament;

use App\Http\Middleware\EnsureUserIsAdmin;
use App\Http\Middleware\CustomFilamentAuthenticate;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Pages;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Widgets;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;
use Filament\Support\Facades\FilamentView;
use Illuminate\Contracts\View\View;

class AdminPanelProvider extends PanelProvider
{
    public function register(): void
    {
        parent::register();

        FilamentView::registerRenderHook(
            'panels::head.end',
            fn (): View => view('filament.admin.custom-styles'),
        );
    }

    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login()
            ->profile()
            // Bell: "export completed — download" and other admin notices. Filament's
            // built-in bell is off because it reads the learners' notifications table;
            // ours (App\Livewire\AdminDatabaseNotifications) reads admin_notifications.
            ->databaseNotificationsPolling('30s')
            ->renderHook(
                \Filament\View\PanelsRenderHook::GLOBAL_SEARCH_AFTER,
                fn () => auth()->check()
                    ? \Illuminate\Support\Facades\Blade::render('@livewire(\App\Livewire\AdminDatabaseNotifications::class)')
                    : '',
            )
            ->renderHook(
                \Filament\View\PanelsRenderHook::GLOBAL_SEARCH_BEFORE,
                fn (): View => view('filament.admin.region-switch'),
            )
            // Create pages: which region's database the new record goes into
            ->renderHook(
                \Filament\View\PanelsRenderHook::PAGE_START,
                fn (array $scopes) => \App\Support\Region::only() && \App\Support\Region::isSuperAdmin()
                    && array_filter($scopes, fn ($page) => is_subclass_of($page, \Filament\Resources\Pages\CreateRecord::class))
                    ? view('filament.admin.save-region') : '',
            )
            ->colors([
                'primary' => Color::Green,
                'gray' => Color::Slate,
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\\Filament\\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\\Filament\\Pages')
            ->pages([
                Pages\Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\\Filament\\Widgets')
            ->widgets([
                \App\Filament\Widgets\AdminStatsWidget::class,
                \App\Filament\Widgets\AdminChartStatsWidget::class,
                \App\Filament\Widgets\AdminTableStatsWidget::class,
                \App\Filament\Widgets\CourseCheckStatsWidget::class,
                \App\Filament\Widgets\LatestCourseChecksWidget::class,
                \App\Filament\Widgets\BaselineStatsWidget::class,
                \App\Filament\Widgets\BaselineBreakdownWidget::class,
                Widgets\AccountWidget::class,
            ])
            ->brandName('Agrisiti')
            ->favicon(asset('images/favicon.ico'))
            ->sidebarCollapsibleOnDesktop()
            ->navigationGroups([
                'System Management', // 'heroicon-o-cog-6-tooth',
                'Course Management',
                'Content Management', // 'heroicon-o-book-open',
                'User Management', // 'heroicon-o-users',
                'Communication', // 'heroicon-o-chat-bubble-left-right',
            ])
            ->maxContentWidth('full')
            ->spa()
            ->darkMode()
            ->topNavigation(false)
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                CustomFilamentAuthenticate::class,
                EnsureUserIsAdmin::class,
            ])
            ->authGuard('web')
            ->authPasswordBroker('users');
    }
}
