<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class QueueVerifyTest extends TestCase
{
    use RefreshDatabase;

    public function test_passes_when_jobs_are_processed(): void
    {
        config(['queue.default' => 'sync']); // a worker that runs the job at once
        $this->artisan('queue:verify', ['--timeout' => 5])->expectsOutputToContain('Background jobs are working')->assertExitCode(0);
    }

    public function test_fails_when_nothing_processes_the_job(): void
    {
        config(['queue.default' => 'database']); // job sits in the table, no worker in tests
        $this->artisan('queue:verify', ['--timeout' => 1])->expectsOutputToContain('No worker processed the test job')->assertExitCode(1);
    }
}
