<?php

namespace App\Console\Commands;

use App\Jobs\QueueHealthCheckJob;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Background-work check for the deploy pipeline: sends a test job through the
 * real queue and waits for a worker to finish it (exports, CV builds, emails
 * and SMS all rely on this). Also reports exports stuck in "Running".
 * Exit code 1 when nothing processed the job.
 */
class QueueVerifyCommand extends Command
{
    protected $signature = 'queue:verify {--timeout=90 : Seconds to wait for a worker}';

    protected $description = 'Prove queue workers process jobs (send a test job and wait for it)';

    public function handle(): int
    {
        $token = (string) Str::uuid();
        QueueHealthCheckJob::dispatch($token);
        $this->line('Sent a test job to the "' . config('queue.default') . '" queue; waiting for a worker…');

        $deadline = microtime(true) + (int) $this->option('timeout');
        while (microtime(true) < $deadline) {
            if (Cache::get("queue-health:{$token}")) {
                $took = round((int) $this->option('timeout') - ($deadline - microtime(true)), 1);
                $this->info("✓ Background jobs are working (test job finished in {$took}s)");
                $this->report();

                return self::SUCCESS;
            }
            usleep(500_000);
        }

        $this->error('✗ No worker processed the test job within ' . $this->option('timeout') . 's — exports, CV builds, emails and SMS will not run.');
        $this->report();

        return self::FAILURE;
    }

    private function report(): void
    {
        if (config('queue.default') === 'database') {
            $this->line('  Pending jobs: ' . DB::table('jobs')->count());
        }
        $failed = DB::table('failed_jobs')->where('failed_at', '>=', now()->subDay())->count();
        $this->line("  Failed jobs (last 24h): {$failed}");
        if (\Illuminate\Support\Facades\Schema::hasTable('exports')) {
            $stuck = DB::table('exports')->whereNull('completed_at')->where('created_at', '<', now()->subHour())->count();
            $this->line("  Exports stuck over an hour: {$stuck}");
            if ($stuck) {
                $this->warn('  ⚠ Some exports never finished — see Admin → User Management → Downloads.');
            }
        }
    }
}
