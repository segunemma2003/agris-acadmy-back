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

        // Admin bell reads admin_notifications (the app's own notifications table holds learner notifications)
        \Livewire\Livewire::component('database-notifications', \App\Livewire\AdminDatabaseNotifications::class);

        // Every admin can open and download any export, not only the one who ran it
        \Illuminate\Support\Facades\Gate::policy(\Filament\Actions\Exports\Models\Export::class, \App\Policies\ExportPolicy::class);
    }
}
