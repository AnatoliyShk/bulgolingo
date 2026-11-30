<?php

namespace Tests\Feature;

use App\Enums\ExerciseType;
use App\Models\Exercise;
use App\Models\Images;
use App\Models\LearningPath;
use App\Models\Lesson;
use App\Models\Lexema;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class StatsTest extends TestCase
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

    /**
     * Enrol $user in a path whose lessons hold the given number of exercises,
     * e.g. [2, 1] builds two lessons with two and one exercise respectively.
     *
     * @param  array<int, int>  $exercisesPerLesson
     * @return array<int, Exercise> every exercise created, in order
     */
    private function enrolledPath(User $user, array $exercisesPerLesson): array
    {
        $path = LearningPath::create(['name' => 'Bulgarian Basics', 'language' => 'bg']);
        $path->users()->attach($user->id);

        $exercises = [];

        foreach ($exercisesPerLesson as $i => $count) {
            $lesson = Lesson::create(['name' => "Lesson {$i}", 'description' => 'Desc']);
            $path->lessons()->attach($lesson->id);

            for ($n = 0; $n < $count; $n++) {
                $exercise = Exercise::create([
                    'name' => "Ex {$i}-{$n}",
                    'decision_type' => ExerciseType::TRUE_FALSE->value,
                    'clause' => [
                        'sentence' => 'Здравей means hello.',
                        'correct_option' => true,
                        'explanation' => 'Здравей is a common Bulgarian greeting.',
                    ],
                ]);

                $lesson->attachExerciseAtEnd($exercise);

                $exercises[] = $exercise;
            }
        }

        return $exercises;
    }

    private function completedLearningPaths(User $user): int
    {
        $value = null;

        $this->actingAs($user)
            ->get(route('stats.show'))
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$value) {
                $value = $page->toArray()['props']['completedLearningPaths'];
            });

        return $value;
    }

    /**
     * @return array{completedLessons: int, completedExercises: int, completedLearningPaths: int}
     */
    private function lessonStats(User $user): array
    {
        $props = null;

        $this->actingAs($user)
            ->get(route('stats.show'))
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$props) {
                $all = $page->toArray()['props'];
                $props = [
                    'completedLessons' => $all['completedLessons'],
                    'completedExercises' => $all['completedExercises'],
                    'completedLearningPaths' => $all['completedLearningPaths'],
                ];
            });

        return $props;
    }

    public function test_only_fully_finished_lessons_are_counted(): void
    {
        $user = User::factory()->create();
        $exercises = $this->enrolledPath($user, [2, 2]);

        // Finish the first lesson and half of the second.
        $user->completedExercises()->syncWithoutDetaching([
            $exercises[0]->id, $exercises[1]->id, $exercises[2]->id,
        ]);

        $stats = $this->lessonStats($user);

        $this->assertSame(1, $stats['completedLessons']);
    }

    public function test_completed_exercises_counts_only_those_in_finished_lessons(): void
    {
        $user = User::factory()->create();
        $exercises = $this->enrolledPath($user, [2, 3]);

        // Two exercises finish lesson one; one more leaves lesson two unfinished.
        $user->completedExercises()->syncWithoutDetaching([
            $exercises[0]->id, $exercises[1]->id, $exercises[2]->id,
        ]);

        $stats = $this->lessonStats($user);

        $this->assertSame(1, $stats['completedLessons']);
        $this->assertSame(2, $stats['completedExercises'], 'the third completion sits in an unfinished lesson');
    }

    public function test_an_empty_lesson_is_never_counted_as_finished(): void
    {
        $user = User::factory()->create();
        $exercises = $this->enrolledPath($user, [1, 0]);

        $user->completedExercises()->syncWithoutDetaching($exercises[0]->id);

        $stats = $this->lessonStats($user);

        $this->assertSame(1, $stats['completedLessons']);
        $this->assertSame(1, $stats['completedExercises']);
    }

    /**
     * A lesson shared by two enrolled paths is one lesson the user finished,
     * not two, and its exercises must not be tallied twice either.
     */
    public function test_a_lesson_in_two_enrolled_paths_is_counted_once(): void
    {
        $user = User::factory()->create();
        $exercises = $this->enrolledPath($user, [2]);

        $shared = Lesson::query()->latest('id')->first();

        $second = LearningPath::create(['name' => 'Second path', 'language' => 'bg']);
        $second->users()->attach($user->id);
        $second->lessons()->attach($shared->id);

        foreach ($exercises as $exercise) {
            $user->completedExercises()->syncWithoutDetaching($exercise->id);
        }

        $stats = $this->lessonStats($user);

        $this->assertSame(1, $stats['completedLessons'], 'the shared lesson is one lesson');
        $this->assertSame(2, $stats['completedExercises'], 'its exercises are not double counted');
        $this->assertSame(2, $stats['completedLearningPaths'], 'both paths are finished by it');
    }

    public function test_path_counts_as_completed_once_every_exercise_in_it_is_done(): void
    {
        $user = User::factory()->create();
        $exercises = $this->enrolledPath($user, [2, 1]);

        foreach ($exercises as $exercise) {
            $user->completedExercises()->syncWithoutDetaching($exercise->id);
        }

        $this->assertSame(1, $this->completedLearningPaths($user));
    }

    public function test_path_is_not_completed_while_a_later_lesson_is_unfinished(): void
    {
        $user = User::factory()->create();
        $exercises = $this->enrolledPath($user, [2, 1]);

        // Finish the first lesson only.
        $user->completedExercises()->syncWithoutDetaching($exercises[0]->id);
        $user->completedExercises()->syncWithoutDetaching($exercises[1]->id);

        $this->assertSame(0, $this->completedLearningPaths($user));
    }

    public function test_enrolled_path_with_no_completions_is_not_counted(): void
    {
        $user = User::factory()->create();
        $this->enrolledPath($user, [1]);

        $this->assertSame(0, $this->completedLearningPaths($user));
    }

    public function test_path_containing_an_empty_lesson_is_not_counted_as_completed(): void
    {
        $user = User::factory()->create();
        $exercises = $this->enrolledPath($user, [1, 0]);

        $user->completedExercises()->syncWithoutDetaching($exercises[0]->id);

        $this->assertSame(0, $this->completedLearningPaths($user));
    }

    public function test_path_with_no_lessons_is_not_counted_as_completed(): void
    {
        $user = User::factory()->create();
        $this->enrolledPath($user, []);

        $this->assertSame(0, $this->completedLearningPaths($user));
    }

    public function test_another_users_completions_do_not_complete_this_users_path(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $exercises = $this->enrolledPath($user, [1]);

        $other->learningPaths()->syncWithoutDetaching(
            LearningPath::query()->latest('id')->first()->id
        );

        foreach ($exercises as $exercise) {
            $other->completedExercises()->syncWithoutDetaching($exercise->id);
        }

        $this->assertSame(1, $this->completedLearningPaths($other));
        $this->assertSame(0, $this->completedLearningPaths($user));
    }

    public function test_stats_page_shows_word_cloud_for_lexemas(): void
    {
        $user = User::factory()->create();

        $apple = Lexema::factory()->create(['word' => 'apple']);
        $bread = Lexema::factory()->create(['word' => 'bread']);

        $user->lexemas()->attach($apple->id, ['reps_total' => 2]);
        $user->lexemas()->attach($bread->id, ['reps_total' => 1]);

        $response = $this
            ->actingAs($user)
            ->get(route('stats.show'));

        $response
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Stats/Show')
                ->where('lexemas', [
                    ['word' => 'apple', 'count' => 2],
                    ['word' => 'bread', 'count' => 1],
                ])
            );
    }

    public function test_stats_page_shows_empty_word_cloud_when_user_has_no_lexemas(): void
    {
        $user = User::factory()->create();

        $response = $this
            ->actingAs($user)
            ->get(route('stats.show'));

        $response
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Stats/Show')
                ->where('lexemas', [])
            );
    }

    public function test_stats_page_shows_top_five_users_by_experience(): void
    {
        $user = User::factory()->create(['name' => 'Middle', 'experience' => 50]);
        User::factory()->create(['name' => 'First', 'experience' => 300]);
        User::factory()->create(['name' => 'Second', 'experience' => 200]);
        User::factory()->create(['name' => 'Third', 'experience' => 100]);
        User::factory()->create(['name' => 'Fifth', 'experience' => 10]);
        User::factory()->create(['name' => 'Excluded', 'experience' => 0]);

        $response = $this
            ->actingAs($user)
            ->get(route('stats.show'));

        $response
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Stats/Show')
                ->has('topUsers', 5)
                ->where('topUsers.0.name', 'First')
                ->where('topUsers.0.experience', 300)
                ->where('topUsers.1.name', 'Second')
                ->where('topUsers.2.experience', 100)
            );
    }

    public function test_current_user_is_flagged_in_top_users(): void
    {
        $user = User::factory()->create(['name' => 'Leader', 'experience' => 999]);

        $response = $this
            ->actingAs($user)
            ->get(route('stats.show'));

        $response
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Stats/Show')
                ->where('topUsers.0.isCurrentUser', true)
            );
    }

    public function test_top_users_carry_an_avatar_url_when_they_have_one(): void
    {
        Storage::fake(Images::DISK);

        $user = User::factory()->create(['name' => 'Leader', 'experience' => 999]);

        $this->actingAs($user)->post(route('profile.avatar.update'), [
            'avatar' => UploadedFile::fake()->image('face.jpg', 200, 200),
        ]);

        $this->actingAs($user->fresh())
            ->get(route('stats.show'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('topUsers.0.name', 'Leader')
                ->where('topUsers.0.avatarUrl', fn ($url) => is_string($url) && $url !== '')
            );
    }

    /**
     * The key has to survive into the entry as a null rather than be absent, or
     * the row has nothing to switch its lettered fallback on.
     */
    public function test_top_users_without_an_avatar_carry_a_null_url(): void
    {
        $user = User::factory()->create(['name' => 'Leader', 'experience' => 999]);

        $this->actingAs($user)
            ->get(route('stats.show'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->has('topUsers.0.avatarUrl')
                ->where('topUsers.0.avatarUrl', null)
            );
    }

    /**
     * The first view caches the leaderboard rows, so an XP change after it
     * does not reorder the board until the entry expires, while the
     * per-viewer flag is still worked out for whoever is looking.
     */
    public function test_top_users_are_cached_but_flagged_per_viewer(): void
    {
        $leader = User::factory()->create(['name' => 'Leader', 'experience' => 300]);
        $runnerUp = User::factory()->create(['name' => 'Runner-up', 'experience' => 200]);

        $this->actingAs($leader)->get(route('stats.show'))->assertOk();

        $runnerUp->forceFill(['experience' => 999])->save();

        $this->actingAs($runnerUp)
            ->get(route('stats.show'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('topUsers.0.name', 'Leader')
                ->where('topUsers.0.isCurrentUser', false)
                ->where('topUsers.1.name', 'Runner-up')
                ->where('topUsers.1.isCurrentUser', true)
            );
    }

    public function test_guest_cannot_view_stats(): void
    {
        $response = $this->get(route('stats.show'));

        $response->assertRedirect(route('login'));
    }
}
