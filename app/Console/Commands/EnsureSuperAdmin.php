<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

/** First admin on a new server. Never changes an account that already exists. */
class EnsureSuperAdmin extends Command
{
    protected $signature = 'admin:ensure';
    protected $description = 'Create the superadmin from FIRST_ADMIN_EMAIL and FIRST_ADMIN_PASSWORD, if missing';

    public function handle(): int
    {
        ['email' => $email, 'password' => $password] = config('regions.first_admin');
        if (! $email || ! $password) {
            $this->info('No first admin configured.');

            return self::SUCCESS;
        }
        if (User::where('email', $email)->exists()) {
            $this->info('Admin account already exists.');

            return self::SUCCESS;
        }
        if (strlen($password) < 12) {
            $this->error('FIRST_ADMIN_PASSWORD must be at least 12 characters.');

            return self::FAILURE;
        }
        User::create(['name' => 'Admin', 'email' => $email, 'password' => bcrypt($password), 'role' => 'admin', 'region' => 'all', 'is_active' => true]);
        $this->info('Superadmin created.');

        return self::SUCCESS;
    }
}
