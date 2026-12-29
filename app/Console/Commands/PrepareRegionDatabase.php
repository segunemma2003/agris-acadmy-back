<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Sets up another region's own database beside this one (deploy/uk/deploy.sh).
 * Run from the main site. Only ever adds: existing data and accounts are left alone.
 */
class PrepareRegionDatabase extends Command
{
    protected $signature = 'region:database {name : Database to create} {--superadmins : Copy missing superadmin accounts into it}';
    protected $description = "Create another region's database, or copy the superadmin accounts into it";

    private const COLUMNS = ['name', 'email', 'password', 'role', 'region', 'is_active', 'email_verified_at', 'created_at', 'updated_at'];

    public function handle(): int
    {
        $name = $this->argument('name');
        if (! preg_match('/^[a-z][a-z0-9_]{2,40}$/', $name) || $name === DB::getDatabaseName()) {
            $this->error('Give the name of a different database (lower-case letters, numbers and _).');

            return self::FAILURE;
        }

        if (! $this->option('superadmins')) {
            DB::statement("CREATE DATABASE IF NOT EXISTS `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            $this->info("Database {$name} is ready.");

            return self::SUCCESS;
        }

        // Same email and password on both panels
        $there = DB::table("{$name}.users");
        $missing = DB::table('users')->where('role', 'admin')->where('region', 'all')->where('is_active', true)
            ->whereNotIn('email', (clone $there)->pluck('email'))
            ->get(self::COLUMNS)->map(fn ($user) => (array) $user)->all();
        $there->insert($missing);
        $this->info(count($missing) . ' superadmin account(s) copied.');

        return self::SUCCESS;
    }
}
