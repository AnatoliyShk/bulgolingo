<?php

namespace Tests\Feature;

use App\Enums\ExerciseType;
use App\Jobs\GenerateExerciseEmbedding;
use App\Models\Exercise;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Laravel\Ai\Embeddings;
use Laravel\Ai\Exceptions\InsufficientCreditsException;
use Laravel\Ai\Exceptions\RateLimitedException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Throwable;

/**
 * The backfill checks the embedding provider's quota before queuing anything,
 * since with the quota spent every queued job would fail the same way.
 */
class GenerateExerciseEmbeddingsCommandTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Queue::fake();
    }

    private function exerciseWithoutEmbedding(): Exercise
    {
        return Exercise::create([
            'name' => 'Ex',
            'decision_type' => ExerciseType::TRUE_FALSE->value,
            'clause' => [
                'sentence' => 'Здравей means hello.',
                'correct_option' => true,
                'explanation' => 'Здравей is a common Bulgarian greeting.',
            ],
        ]);
    }

    /**
     * @return array<string, array{Throwable}>
     */
    public static function quotaErrors(): array
    {
        return [
            'rate limited' => [RateLimitedException::forProvider('gemini')],
            'out of credits' => [InsufficientCreditsException::forProvider('gemini')],
        ];
    }

    #[DataProvider('quotaErrors')]
    public function test_a_spent_quota_skips_the_backfill_and_logs_why(Throwable $quotaError): void
    {
        $this->exerciseWithoutEmbedding();
        Embeddings::fake(fn () => throw $quotaError);
        Log::spy();

        $this->artisan('app:generate-exercise-embeddings-command')->assertFailed();

        Queue::assertNotPushed(GenerateExerciseEmbedding::class);
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context) => str_contains($message, 'Embedding backfill skipped')
            && $context['provider_error'] === $quotaError->getMessage()
            && $context['exercises_waiting'] >= 1);
    }

    public function test_with_quota_left_every_missing_exercise_is_queued(): void
    {
        $exercise = $this->exerciseWithoutEmbedding();
        Embeddings::fake(fn () => [Embeddings::fakeEmbedding(768)]);

        $this->artisan('app:generate-exercise-embeddings-command')->assertSuccessful();

        Queue::assertPushed(GenerateExerciseEmbedding::class, fn (GenerateExerciseEmbedding $job) => $job->exercise->is($exercise));
    }

    // With nothing to embed there is no backfill to protect, so the provider
    // is not called at all, not even for the quota check.
    public function test_nothing_missing_means_no_quota_check(): void
    {
        DB::table('exercises')->whereNull('embedding')->update([
            'embedding' => '['.implode(',', array_fill(0, 768, 0.1)).']',
        ]);
        Embeddings::fake();

        $this->artisan('app:generate-exercise-embeddings-command')->assertSuccessful();

        Embeddings::assertNothingGenerated();
        Queue::assertNotPushed(GenerateExerciseEmbedding::class);
    }
}
