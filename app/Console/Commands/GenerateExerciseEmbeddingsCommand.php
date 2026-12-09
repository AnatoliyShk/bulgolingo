<?php

namespace App\Console\Commands;

use App\Jobs\GenerateExerciseEmbedding;
use App\Models\Exercise;
use App\Services\SiteSettingsService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Ai\Exceptions\InsufficientCreditsException;
use Laravel\Ai\Exceptions\RateLimitedException;

#[Signature('app:generate-exercise-embeddings-command {--force : Re-embed exercises that already have an embedding}')]
#[Description('Queue embedding generation for exercises that have none')]
class GenerateExerciseEmbeddingsCommand extends Command
{
    public function __construct(private readonly SiteSettingsService $settings)
    {
        parent::__construct();
    }

    /**
     * Refuses to queue anything while embedding search is turned off in the
     * admin settings, since each job would only skip itself when it ran.
     *
     * When there is work to queue, the provider's quota is checked first
     * (providerQuotaError()): with the quota spent, every queued job would
     * fail the same way, as the September backfill did, so nothing is queued
     * and a warning is logged instead. The next scheduled run tries again.
     */
    public function handle(): int
    {
        if (! $this->settings->embeddingSearchEnabled()) {
            $this->warn('Embedding search is turned off in the admin settings. Turn it on to generate embeddings.');

            return self::FAILURE;
        }

        $force = $this->option('force');

        $query = Exercise::query();

        if (! $force) {
            $query->whereNull('embedding');
        }

        $total = $query->count();

        if ($total === 0) {
            $this->info('All exercises already have embeddings.');

            return self::SUCCESS;
        }

        if ($quotaError = $this->providerQuotaError()) {
            Log::warning('Embedding backfill skipped: the embedding provider has no quota left.', [
                'exercises_waiting' => $total,
                'provider_error' => $quotaError,
            ]);
            $this->warn("Skipped: the embedding provider has no quota left ({$quotaError}). {$total} exercises are still waiting.");

            return self::FAILURE;
        }

        $this->info("Exercises to process: {$total}");

        $bar = $this->output->createProgressBar($total);
        $bar->start();

        $query->chunkById(100, function ($exercises) use ($bar) {
            foreach ($exercises as $exercise) {
                GenerateExerciseEmbedding::dispatch($exercise);
                $bar->advance();
            }
        });

        $bar->finish();
        $this->newLine(2);
        $this->info("Queued {$total} embedding jobs. Make sure a queue worker is running (php artisan queue:work).");

        return self::SUCCESS;
    }

    /**
     * Sends one short text to the embedding provider and returns its error
     * message when it refuses for quota (rate limited, or out of credits), or
     * null when it answers. The result is never cached, so the call always
     * reaches the provider. Any other failure is thrown, as a backfill could
     * not run through it either.
     */
    private function providerQuotaError(): ?string
    {
        try {
            Str::of('quota check')->toEmbeddings(cache: false);

            return null;
        } catch (RateLimitedException|InsufficientCreditsException $e) {
            return $e->getMessage();
        }
    }
}
