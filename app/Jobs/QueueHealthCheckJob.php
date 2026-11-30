<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;

/** Proves a queue worker picked a job up: marks the token it was given as done. */
class QueueHealthCheckJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public function __construct(public string $token) {}

    public function handle(): void
    {
        Cache::put("queue-health:{$this->token}", now()->toIso8601String(), now()->addMinutes(10));
    }
}
