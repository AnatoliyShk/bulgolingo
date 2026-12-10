<?php

use App\Console\Commands\CreateReviewLogPartitions;
use App\Console\Commands\GenerateExerciseEmbeddingsCommand;
use Database\Seeders\E2eSeeder;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Laravel\Telescope\Console\PruneCommand;
use Prometheus\CollectorRegistry;

// Only the depth is published: the queues run on RabbitMQ, and Laravel's queue
// API reports how many jobs wait there, not how long the oldest has waited.
Schedule::call(function (CollectorRegistry $registry) {
    foreach (['default', 'emails', 'learning_path'] as $queue) {
        $registry->getOrRegisterGauge('laravel', 'queue_depth', 'Pending jobs', ['queue'])
            ->set(Queue::size($queue), [$queue]);
    }
})->everyMinute()->name('prometheus-queue-metrics')->onOneServer();

/*
 * Laravel's database cache store only drops an expired row when that exact key
 * is read again, and the login throttler's keys — one per email/address pair —
 * are never read a second time. Left alone the table grows without bound and
 * the rate-limit lookup that every login performs pays for the bloat, so
 * expired rows are swept here instead. A no-op unless the default store is the
 * database one, and safe to run against an already-clean table.
 */
Schedule::call(function () {
    if (config('cache.default') !== 'database') {
        return;
    }

    $store = config('cache.stores.database');
    $table = $store['table'] ?? 'cache';

    DB::connection($store['connection'] ?? null)
        ->table($table)
        ->where('expiration', '<=', now()->getTimestamp())
        ->delete();

    DB::connection($store['lock_connection'] ?? $store['connection'] ?? null)
        ->table($store['lock_table'] ?? $table.'_locks')
        ->where('expiration', '<=', now()->getTimestamp())
        ->delete();
})->hourly()->name('prune-expired-cache-rows')->onOneServer();

// review_logs has no DEFAULT partition, so each month's partition must exist
// before its first log; daily keeps three months ahead even if runs are missed.
Schedule::command(CreateReviewLogPartitions::class)->daily()->onOneServer();

// New exercises, and edited ones (ExerciseObserver drops a stale embedding),
// have no embedding until this queues one, so they reach search within a day.
// The command checks the provider's quota first and skips the run when it is spent.
Schedule::command(GenerateExerciseEmbeddingsCommand::class)->daily()->onOneServer();

// Telescope keeps its records in the app database and never removes them on
// its own; two days still covers looking into a failure the next morning.
Schedule::command(PruneCommand::class, ['--hours' => 48])->daily()->onOneServer();

// Prints the ids of the E2eSeeder fixtures as KEY=value lines, so CI can
// append them to $GITHUB_ENV for the Playwright specs to read.
Artisan::command('e2e:fixture-env', function () {
    foreach (E2eSeeder::fixtureEnv() as $key => $value) {
        $this->line("{$key}={$value}");
    }
})->purpose('Print the E2E_* variables for the seeded Playwright fixtures');
