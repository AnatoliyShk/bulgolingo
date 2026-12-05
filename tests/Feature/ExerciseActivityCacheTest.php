<?php

namespace Tests\Feature;

use App\Enums\ExerciseType;
use App\Models\Exercise;
use App\Models\Lesson;
use App\Models\User;
use App\Models\UserExerciseCompletion;
use App\Services\ExerciseActivityCacheService;
use App\Services\StatsService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class ExerciseActivityCacheTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::store('redis')->flush();
    }

    protected function tearDown(): void
    {
        Cache::store('redis')->flush();

        parent::tearDown();
    }

    private function lesson(): Lesson
    {
        return Lesson::create(['name' => 'Greetings', 'description' => 'Basic greetings']);
    }

    private function exercise(Lesson $lesson, ExerciseType $type = ExerciseType::TRUE_FALSE): Exercise
    {
        $clause = match ($type) {
            ExerciseType::MULTIPLE_CHOICE => [
                'pairs' => [
                    ['Здравей', 'Hello'],
                    ['Благодаря', 'Thank you'],
                    ['Вода', 'Water'],
                    ['Хляб', 'Bread'],
                    ['Приятел', 'Friend'],
                ],
                'explanation' => 'Здравей means hello.',
            ],
            default => [
                'sentence' => 'Здравей means hello.',
                'correct_option' => true,
                'explanation' => 'Здравей is a common Bulgarian greeting.',
            ],
        };

        $exercise = Exercise::create([
            'name' => 'Ex',
            'decision_type' => $type->value,
            'clause' => $clause,
        ]);

        $lesson->attachExerciseAtEnd($exercise);

        return $exercise;
    }

    private function days(): Collection
    {
        return collect(range(48, 0))->map(fn ($i) => Carbon::today(config('learning.timezone'))->subDays($i)->toDateString());
    }

    /**
     * @return Collection<string, Collection<string, int>>
     */
    private function zeroCounts(Collection $days): Collection
    {
        return collect(ExerciseType::cases())->mapWithKeys(
            fn ($type) => [$type->value => $days->mapWithKeys(fn ($d) => [$d => 0])]
        );
    }

    public function test_stats_page_falls_back_to_database_and_warms_cache_when_nothing_cached(): void
    {
        $user = User::factory()->create();
        $lesson = $this->lesson();
        $exercise = $this->exercise($lesson);

        $user->completedExercises()->syncWithoutDetaching($exercise->id);

        $response = $this->actingAs($user)->get(route('stats.show'));

        $response->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Stats/Show')
            ->where('activityByType', function ($activityByType) {
                $trueFalse = collect($activityByType)->firstWhere('type', 'true_false');

                return array_sum($trueFalse['values']) === 1;
            })
        );

        $cached = app(ExerciseActivityCacheService::class)->get($user->id, $this->days());

        $this->assertNotNull($cached);
        $this->assertSame(1, $cached['true_false']->last());
    }

    /**
     * The database fallback has to reach as far back as the chart draws, so a
     * completion at the far end of the window lands in its own week instead of
     * the zeros a narrower lookback used to leave there. 40 days ago is the
     * second of the seven weekly buckets.
     */
    public function test_stats_page_counts_activity_from_the_far_end_of_the_window(): void
    {
        $user = User::factory()->create();
        $lesson = $this->lesson();
        $exercise = $this->exercise($lesson);

        $user->completedExercises()->syncWithoutDetaching($exercise->id);

        DB::table('user_exercise_completions')
            ->where('user_id', $user->id)
            ->where('exercise_id', $exercise->id)
            ->update(['created_at' => now()->subDays(40)->startOfDay()]);

        $response = $this->actingAs($user)->get(route('stats.show'));

        $response->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Stats/Show')
            ->where('activityByType', function ($activityByType) {
                $trueFalse = collect($activityByType)->firstWhere('type', 'true_false');

                return $trueFalse['values'][1] === 1 && array_sum($trueFalse['values']) === 1;
            })
        );
    }

    /**
     * Nothing is completed in the database, and the cache is pre-warmed with
     * values that disagree with it, so a correct implementation must read them
     * from Redis rather than recompute.
     */
    public function test_stats_page_reads_from_redis_cache_when_present(): void
    {
        $user = User::factory()->create();
        $lesson = $this->lesson();
        $exercise = $this->exercise($lesson);

        $days = $this->days();
        $today = $days->last();

        $countsByTypeAndDay = $this->zeroCounts($days);
        $countsByTypeAndDay['true_false'][$today] = 7;

        app(ExerciseActivityCacheService::class)->warm($user->id, $days, $countsByTypeAndDay);

        $response = $this->actingAs($user)->get(route('stats.show'));

        $response->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Stats/Show')
            ->where('activityByType', function ($activityByType) {
                $trueFalse = collect($activityByType)->firstWhere('type', 'true_false');

                return $trueFalse['values'][6] === 7;
            })
        );
    }

    public function test_completing_exercise_increments_warmed_activity_cache(): void
    {
        $user = User::factory()->create();
        $lesson = $this->lesson();
        $exercise = $this->exercise($lesson, ExerciseType::MULTIPLE_CHOICE);

        $days = $this->days();
        app(ExerciseActivityCacheService::class)->warm($user->id, $days, $this->zeroCounts($days));

        $this->actingAs($user)->post(route('exercise.complete', $exercise));

        $this->assertSame(1, app(ExerciseActivityCacheService::class)->get($user->id, $days)['multiple_choice']->last());
    }

    public function test_activity_cache_is_not_touched_when_not_previously_warmed(): void
    {
        $user = User::factory()->create();
        $lesson = $this->lesson();
        $exercise = $this->exercise($lesson, ExerciseType::MULTIPLE_CHOICE);

        $this->actingAs($user)->post(route('exercise.complete', $exercise));

        $this->assertNull(app(ExerciseActivityCacheService::class)->get($user->id, $this->days()));
        $this->assertSame(0, Cache::store('redis')->connection()->exists(
            Cache::store('redis')->getStore()->getPrefix().ExerciseActivityCacheService::key($user->id)
        ));
    }

    /**
     * phpredis keeps a failed command's error on the connection, and a
     * long-lived worker keeps the connection. The adjust script answers nil
     * for a user with no cached window, which phpredis reports as false; that
     * must still read as "nothing to adjust", not as a failed script that
     * fails the completion, whatever error an earlier command left behind.
     */
    public function test_a_stale_redis_error_does_not_fail_a_completion(): void
    {
        $user = User::factory()->create();
        $exercise = $this->exercise($this->lesson(), ExerciseType::MULTIPLE_CHOICE);

        Cache::store('redis')->connection()->client()->rawCommand('NOSUCHCOMMAND');

        $this->actingAs($user)->post(route('exercise.complete', $exercise))->assertRedirect();

        $this->assertDatabaseHas('user_exercise_completions', ['user_id' => $user->id, 'exercise_id' => $exercise->id]);
    }

    /**
     * The window is one hash, so a day that has scrolled out of it has to go
     * with the rewrite rather than linger as a field nothing reads.
     */
    public function test_warming_drops_days_that_have_left_the_window(): void
    {
        $user = User::factory()->create();

        $days = $this->days();
        app(ExerciseActivityCacheService::class)->warm($user->id, $days, $this->zeroCounts($days));

        $later = $days->map(fn ($day) => Carbon::parse($day)->addDays(49)->toDateString());
        app(ExerciseActivityCacheService::class)->warm($user->id, $later, $this->zeroCounts($later));

        $this->assertNull(app(ExerciseActivityCacheService::class)->get($user->id, $days));
        $this->assertNotNull(app(ExerciseActivityCacheService::class)->get($user->id, $later));
    }

    /**
     * The 49 learner days of the chart's window, ending on $lastDay.
     */
    private function daysEndingOn(string $lastDay): Collection
    {
        return collect(range(48, 0))->map(fn ($i) => Carbon::parse($lastDay)->subDays($i)->toDateString());
    }

    /**
     * 22:30 UTC on 28 November is 00:30 on the 29th in Sofia, the learner
     * time zone, where the streak already counts it. The database fallback
     * has to end the window on the 29th and put the completion there, not on
     * the UTC date.
     */
    public function test_a_completion_after_learner_midnight_is_counted_on_the_learner_day(): void
    {
        config(['learning.timezone' => 'Europe/Sofia']);

        $user = User::factory()->create();
        $exercise = $this->exercise($this->lesson());
        $at = Carbon::parse('2026-11-28 22:30:00', 'UTC');

        UserExerciseCompletion::record($user, $exercise, $at);

        app(StatsService::class)->build($user, $at);

        $cached = app(ExerciseActivityCacheService::class)->get($user->id, $this->daysEndingOn('2026-11-29'));

        $this->assertNotNull($cached);
        $this->assertSame(1, $cached['true_false']->last());
        $this->assertSame(1, $cached['true_false']->sum());
    }

    /**
     * The same moment through the warm-cache path: the increment a completion
     * makes lands on the learner day, matching what the database fallback
     * would have counted.
     */
    public function test_recording_after_learner_midnight_increments_the_learner_day(): void
    {
        config(['learning.timezone' => 'Europe/Sofia']);

        $user = User::factory()->create();
        $exercise = $this->exercise($this->lesson());
        $days = $this->daysEndingOn('2026-11-29');

        app(ExerciseActivityCacheService::class)->warm($user->id, $days, $this->zeroCounts($days));

        UserExerciseCompletion::record($user, $exercise, Carbon::parse('2026-11-28 22:30:00', 'UTC'));

        $cached = app(ExerciseActivityCacheService::class)->get($user->id, $days);

        $this->assertSame(1, $cached['true_false']->last());
        $this->assertSame(0, $cached['true_false']->get(47));
    }
}
