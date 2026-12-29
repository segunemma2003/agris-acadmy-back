<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Pusher\Pusher;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Register Pusher instance
        $this->app->singleton(Pusher::class, function ($app) {
            return new Pusher(
                config('services.pusher.key'),
                config('services.pusher.secret'),
                config('services.pusher.app_id'),
                config('services.pusher.options')
            );
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Fix for MySQL/MariaDB "Specified key was too long" error
        // Set default string length to 191 for utf8mb4 compatibility
        Schema::defaultStringLength(191);

        // The admin bell must never touch the learners' `notifications` table. Pages
        // opened before the custom bell (or anything naming Filament's bell) still
        // call these component names, so point them at our admin_notifications bell.
        foreach (['filament.livewire.database-notifications', 'database-notifications'] as $name) {
            \Livewire\Livewire::component($name, \App\Livewire\AdminDatabaseNotifications::class);
        }

        // Regional sites: limits staff panels and the partner dashboard to a region
        \App\Support\Region::register();
        \Filament\Support\Facades\FilamentView::registerRenderHook(
            \Filament\View\PanelsRenderHook::AUTH_LOGIN_FORM_BEFORE,
            fn () => \App\Support\Region::only() ? view('filament.admin.region-menu') : '',
        );

        // Every admin can open and download any export, not only the one who ran it
        \Illuminate\Support\Facades\Gate::policy(\Filament\Actions\Exports\Models\Export::class, \App\Policies\ExportPolicy::class);
    }
}
