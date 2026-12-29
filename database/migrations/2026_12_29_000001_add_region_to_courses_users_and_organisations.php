<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Regional sites: ng = main site, uk = Agrisiti Learn (/uk), all = both.
 * Everything that already exists belongs to the main site. Existing admins get
 * "all", so they keep seeing everything (superadmin).
 */
return new class extends Migration
{
    private const TABLES = ['courses', 'users', 'organisations', 'support_messages', 'chatbot_sessions'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->string('region', 8)->default(config('regions.only') ?: 'ng')->index();
            });
        }

        DB::table('users')->where('role', 'admin')->update(['region' => 'all']);
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropIndex(['region']);
                $table->dropColumn('region');
            });
        }
    }
};
