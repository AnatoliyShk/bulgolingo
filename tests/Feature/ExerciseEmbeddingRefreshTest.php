<?php

namespace Tests\Feature;

use App\Enums\ExerciseType;
use App\Jobs\GenerateExerciseEmbedding;
use App\Models\Exercise;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class ExerciseEmbeddingRefreshTest extends TestCase
{
    use DatabaseTransactions;

    private function embeddedExercise(): Exercise
    {
        $exercise = Exercise::create([
            'name' => 'Ex',
            'decision_type' => ExerciseType::TRUE_FALSE->value,
            'clause' => [
                'sentence' => 'Здравей means hello.',
                'correct_option' => true,
                'explanation' => 'Здравей is a common Bulgarian greeting.',
            ],
        ]);

        $exercise->embedding = array_fill(0, 768, 0.1);
        $exercise->saveQuietly();

        return $exercise->fresh();
    }

    /**
     * The vector was made from the old sentence, so an edit of the content
     * drops it rather than leaving the exercise matched on text it no longer
     * holds; the scheduled command embeds it again.
     */
    public function test_editing_the_content_drops_the_stale_embedding(): void
    {
        $exercise = $this->embeddedExercise();

        $exercise->update(['clause' => [
            'sentence' => 'Благодаря means thank you.',
            'correct_option' => true,
            'explanation' => 'Благодаря is how you thank someone.',
        ]]);

        $this->assertNull($exercise->fresh()->embedding);
    }

    // The name is not part of the embedded text, so renaming keeps the vector.
    public function test_renaming_keeps_the_embedding(): void
    {
        $exercise = $this->embeddedExercise();

        $exercise->update(['name' => 'Renamed']);

        $this->assertNotNull($exercise->fresh()->embedding);
    }

    // A second job for an exercise already waiting in the queue is not queued again.
    public function test_an_exercise_is_queued_for_embedding_only_once_at_a_time(): void
    {
        Queue::fake();
        $exercise = $this->embeddedExercise();

        GenerateExerciseEmbedding::dispatch($exercise);
        GenerateExerciseEmbedding::dispatch($exercise);

        Queue::assertPushed(GenerateExerciseEmbedding::class, 1);
    }

    public function test_missing_embeddings_are_generated_once_a_day(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event) => str_contains((string) $event->command, 'app:generate-exercise-embeddings-command'));

        $this->assertNotNull($event);
        $this->assertSame('0 0 * * *', $event->expression);
    }
}
