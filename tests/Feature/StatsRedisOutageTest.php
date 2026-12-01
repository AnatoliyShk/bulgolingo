<?php

namespace Tests\Feature;

use App\Enums\ExerciseType;
use App\Models\Exercise;
use App\Models\LearningPath;
use App\Models\Lesson;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class StatsRedisOutageTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * Points the cache's Redis connection at a port nothing listens on, with
     * no retries, so every cache call fails the way it does in an outage. The
     * Redis manager copies its config when it is built, which TestCase::setUp()
     * has already done, so it is dropped and rebuilt rather than purged.
     */
    private function takeRedisDown(): void
    {
        config([
            'database.redis.cache.host' => '127.0.0.1',
            'database.redis.cache.port' => 1,
            'database.redis.cache.max_retries' => 0,
        ]);

        $this->app->forgetInstance('redis');
        Redis::clearResolvedInstance('redis');
        Cache::forgetDriver('redis');
    }

    /**
     * With Redis unreachable the stats page still renders, every number on
     * it worked out from the database, and completing an exercise, whose
     * cache bookkeeping writes to the same Redis, still goes through.
     */
    public function test_the_stats_page_and_completions_work_without_redis(): void
    {
        $this->takeRedisDown();

        $user = User::factory()->create(['name' => 'Leader', 'experience' => 999]);
        $path = LearningPath::create(['name' => 'Bulgarian Basics', 'language' => 'bg']);
        $path->users()->attach($user->id);
        $lesson = Lesson::create(['name' => 'Greetings', 'description' => 'Desc']);
        $path->lessons()->attach($lesson->id);
        $exercise = Exercise::create([
            'name' => 'Ex',
            'decision_type' => ExerciseType::TRUE_FALSE->value,
            'clause' => [
                'sentence' => 'Здравей means hello.',
                'correct_option' => true,
                'explanation' => 'Здравей is a common Bulgarian greeting.',
            ],
        ]);
        $lesson->attachExerciseAtEnd($exercise);

        $this->actingAs($user)->post(route('exercise.complete', $exercise))->assertRedirect();

        $this->actingAs($user)
            ->get(route('stats.show'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Stats/Show')
                ->where('completedLessons', 1)
                ->where('completedExercises', 1)
                ->where('completedLearningPaths', 1)
                ->where('topUsers.0.name', 'Leader')
                ->where('activityByType', fn ($activity) => array_sum(
                    collect($activity)->firstWhere('type', 'true_false')['values']
                ) === 1)
            );
    }
}
