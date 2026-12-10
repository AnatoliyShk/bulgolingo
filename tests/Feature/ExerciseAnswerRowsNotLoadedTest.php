<?php

namespace Tests\Feature;

use App\Enums\ExerciseType;
use App\Mcp\Servers\ContentServer;
use App\Mcp\Tools\ListExercisesTool;
use App\Mcp\Tools\SearchContentTool;
use App\Models\Exercise;
use App\Models\LearningPath;
use App\Models\Lesson;
use App\Models\User;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Laravel\Ai\Embeddings;
use Tests\TestCase;

/**
 * Exercise loads its options and word pairs with every query by default, for
 * the players and the admin form that read the clause. The routes below never
 * read it, so they must not pay for those two queries.
 */
class ExerciseAnswerRowsNotLoadedTest extends TestCase
{
    use DatabaseTransactions;

    private function exerciseInLesson(): Exercise
    {
        $exercise = Exercise::create([
            'name' => 'Animal',
            'decision_type' => ExerciseType::FILL_IN_THE_BLANK->value,
            'clause' => [
                'sentence' => 'The ___ is an animal.',
                'options' => ['Куче', 'Котка'],
                'correct_option' => 0,
                'explanation' => 'Test.',
            ],
        ]);

        Lesson::create(['name' => 'Animals', 'description' => 'D'])->attachExerciseAtEnd($exercise);

        return $exercise;
    }

    /**
     * Runs $call and returns every SQL statement it sent that touches the
     * option or word-pair tables.
     *
     * @return list<string>
     */
    private function answerRowQueries(callable $call): array
    {
        $queries = [];

        DB::listen(function (QueryExecuted $query) use (&$queries) {
            if (preg_match('/exercise_options|exercise_word_pairs/', $query->sql)) {
                $queries[] = $query->sql;
            }
        });

        $call();

        return $queries;
    }

    public function test_completing_an_exercise_does_not_load_its_answer_rows(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $exercise = $this->exerciseInLesson();

        $queries = $this->answerRowQueries(fn () => $this->actingAs($user)
            ->post(route('exercise.complete', $exercise))
            ->assertRedirect());

        $this->assertSame([], $queries);
        $this->assertDatabaseHas('user_exercise_completions', ['user_id' => $user->id, 'exercise_id' => $exercise->id]);
    }

    public function test_completing_an_exercise_that_does_not_exist_is_not_found(): void
    {
        $this->actingAs(User::factory()->create())
            ->post(route('exercise.complete', 999_999_999))
            ->assertNotFound();
    }

    public function test_listing_exercises_over_mcp_does_not_load_their_answer_rows(): void
    {
        $exercise = $this->exerciseInLesson();

        $queries = $this->answerRowQueries(fn () => ContentServer::tool(ListExercisesTool::class, ['limit' => 100])
            ->assertOk()
            ->assertSee($exercise->uuid));

        $this->assertSame([], $queries);
    }

    // The search behind the tutor and MCP returns each match with its lessons
    // and paths but never its answers. The lesson and path still arriving
    // shows the explicit loads survive dropping the default ones.
    public function test_searching_exercises_does_not_load_their_answer_rows(): void
    {
        $exercise = $this->exerciseInLesson();
        $exercise->embedding = array_fill(0, 768, 0.1);
        $exercise->saveQuietly();
        LearningPath::create(['name' => 'Animal path', 'language' => 'bg'])->lessons()->attach($exercise->lessons()->first()->id);
        Embeddings::fake(fn () => [array_fill(0, 768, 0.1)]);

        $queries = $this->answerRowQueries(fn () => ContentServer::tool(SearchContentTool::class, ['query' => 'animals'])
            ->assertOk()
            ->assertSee(['Animal path', 'Animals']));

        $this->assertSame([], $queries);
    }
}
