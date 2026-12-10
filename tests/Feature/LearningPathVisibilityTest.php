<?php

namespace Tests\Feature;

use App\Enums\ExerciseType;
use App\Enums\LanguageLevel;
use App\Enums\LearningPathType;
use App\Models\Exercise;
use App\Models\LearningPath;
use App\Models\Lesson;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class LearningPathVisibilityTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * One path of each type, named after the type so an assertion can say which
     * one leaked without holding on to ids. All share the catalog's default
     * level so the level filter never confounds a type-visibility assertion.
     *
     * @return array<string, LearningPath>
     */
    private function oneOfEachType(): array
    {
        $made = [];

        foreach (LearningPathType::cases() as $type) {
            $made[$type->value] = LearningPath::create([
                'name' => $type->value.' path',
                'language' => 'bg',
                'type' => $type->value,
                'level' => LanguageLevel::A2,
            ]);
        }

        return $made;
    }

    /**
     * The path names the catalog offered this viewer, which is the surface the
     * visibility rule exists to control.
     *
     * @return array<int, string>
     */
    private function catalogFor(?User $user): array
    {
        $names = [];

        $request = $user ? $this->actingAs($user) : $this;

        $request->get(route('learning-paths.index'))
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$names) {
                $names = array_column($page->toArray()['props']['paths'], 'name');
            });

        return $names;
    }

    public function test_a_path_is_regular_unless_it_says_otherwise(): void
    {
        $path = LearningPath::create(['name' => 'Untyped', 'language' => 'bg']);

        $this->assertSame(LearningPathType::Regular, $path->fresh()->type);
    }

    public function test_a_guest_sees_only_regular_paths(): void
    {
        $this->oneOfEachType();

        $this->assertSame(['regular path'], $this->catalogFor(null));
    }

    public function test_a_regular_user_sees_only_regular_paths(): void
    {
        $this->oneOfEachType();
        $user = User::factory()->create();

        $this->assertSame(['regular path'], $this->catalogFor($user));
    }

    public function test_a_premium_user_sees_regular_and_premium_paths(): void
    {
        $this->oneOfEachType();
        $user = User::factory()->premium()->create();

        $names = $this->catalogFor($user);

        sort($names);
        $this->assertSame(['premium path', 'regular path'], $names);
    }

    public function test_an_admin_sees_every_type_including_test(): void
    {
        $this->oneOfEachType();
        $admin = User::factory()->admin()->create();

        $names = $this->catalogFor($admin);

        sort($names);
        $this->assertSame(['premium path', 'regular path', 'test path'], $names);
    }

    public function test_a_hidden_path_cannot_be_opened_by_id(): void
    {
        $paths = $this->oneOfEachType();
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('learning-paths.show', $paths['test']))
            ->assertNotFound();

        $this->actingAs($user)
            ->get(route('learning-paths.show', $paths['premium']))
            ->assertNotFound();

        $this->actingAs($user)
            ->get(route('learning-paths.show', $paths['regular']))
            ->assertOk();
    }

    public function test_a_hidden_path_cannot_be_started_by_id(): void
    {
        $paths = $this->oneOfEachType();
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post(route('learning-paths.start', $paths['premium']))
            ->assertNotFound();

        $this->assertDatabaseMissing('learning_path_user', [
            'user_id' => $user->id,
            'learning_path_id' => $paths['premium']->id,
        ]);
    }

    public function test_a_premium_user_can_open_and_start_a_premium_path(): void
    {
        $paths = $this->oneOfEachType();
        $user = User::factory()->premium()->create();

        $this->actingAs($user)
            ->get(route('learning-paths.show', $paths['premium']))
            ->assertOk();

        $this->actingAs($user)
            ->post(route('learning-paths.start', $paths['premium']))
            ->assertRedirect();

        $this->assertDatabaseHas('learning_path_user', [
            'user_id' => $user->id,
            'learning_path_id' => $paths['premium']->id,
        ]);
    }

    /**
     * A lesson of $path with one exercise, for the routes that take a lesson
     * or exercise id rather than the path's.
     *
     * @return array{0: Lesson, 1: Exercise}
     */
    private function lessonIn(LearningPath $path): array
    {
        $lesson = Lesson::create(['name' => 'L', 'description' => 'D']);
        $path->lessons()->attach($lesson->id);

        $exercise = Exercise::create([
            'name' => 'Ex',
            'decision_type' => ExerciseType::TRUE_FALSE->value,
            'clause' => [
                'sentence' => 'Здравей means hello.',
                'correct_option' => true,
                'explanation' => 'Greeting.',
            ],
        ]);
        $lesson->attachExerciseAtEnd($exercise);

        return [$lesson, $exercise];
    }

    public function test_a_hidden_paths_lessons_and_exercises_cannot_be_opened_by_id(): void
    {
        $paths = $this->oneOfEachType();
        $user = User::factory()->create();
        [$lesson, $exercise] = $this->lessonIn($paths['premium']);

        $this->get(route('lesson.show', $lesson))->assertNotFound();
        $this->get(route('exercise.show', $exercise))->assertNotFound();

        $this->actingAs($user)->get(route('lesson.show', $lesson))->assertNotFound();
        $this->actingAs($user)->get(route('exercise.show', $exercise))->assertNotFound();
        $this->actingAs($user)->post(route('exercise.complete', $exercise))->assertNotFound();

        $this->assertDatabaseMissing('user_exercise_completions', ['user_id' => $user->id]);
    }

    /**
     * One visible path is enough: a lesson shared by a premium and a regular
     * path stays open to everyone, and a premium user opens a premium one.
     */
    public function test_a_lesson_opens_through_any_path_the_user_can_see(): void
    {
        $paths = $this->oneOfEachType();
        [, $premiumExercise] = $this->lessonIn($paths['premium']);
        [$shared, $sharedExercise] = $this->lessonIn($paths['test']);
        $paths['regular']->lessons()->attach($shared->id);

        $this->get(route('exercise.show', $sharedExercise))->assertOk();
        $this->get(route('lesson.show', $shared))->assertRedirect(route('exercise.show', $sharedExercise));

        $this->actingAs(User::factory()->premium()->create())
            ->get(route('exercise.show', $premiumExercise))
            ->assertOk();
    }

    public function test_an_admin_can_set_the_type_through_the_admin_form(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->post(route('admin.learning-paths.store'), [
                'name' => 'Paid track',
                'language' => 'bg',
                'type' => LearningPathType::Premium->value,
            ])
            ->assertRedirect(route('admin.learning-paths.index'));

        $this->assertDatabaseHas('learning_paths', [
            'name' => 'Paid track',
            'type' => LearningPathType::Premium->value,
        ]);
    }

    public function test_an_unknown_type_is_rejected(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)
            ->post(route('admin.learning-paths.store'), [
                'name' => 'Nope',
                'language' => 'bg',
                'type' => 'enterprise',
            ])
            ->assertSessionHasErrors('type');
    }

    /**
     * An admin can hide a path students are already enrolled in by switching
     * its type. Opening it is then a 404, so it must leave every place that
     * links to it too: the in-progress list, the catalog's own section and the
     * welcome page's "continue" button.
     */
    public function test_a_path_hidden_after_enrolling_leaves_the_users_own_lists(): void
    {
        $user = User::factory()->create();
        $path = LearningPath::create(['name' => 'Soon hidden', 'language' => 'bg', 'type' => LearningPathType::Regular]);
        $lesson = Lesson::create(['name' => 'Greetings', 'description' => 'D']);
        $lesson->attachExerciseAtEnd(Exercise::create([
            'name' => 'Ex',
            'decision_type' => ExerciseType::TRUE_FALSE->value,
            'clause' => ['sentence' => 'Здравей means hello.', 'correct_option' => true, 'explanation' => 'E.'],
        ]));
        $path->lessons()->attach($lesson->id);
        $user->learningPaths()->attach($path->id);

        $ownPaths = fn () => $this->actingAs($user)->get(route('learning-paths.in-progress'))
            ->assertOk()
            ->inertiaProps('unfinishedPaths');
        $continueLessonId = fn () => $this->actingAs($user)->get('/')->inertiaProps('continueLessonId');

        $this->assertSame(['Soon hidden'], array_column($ownPaths(), 'name'));
        $this->assertSame($lesson->id, $continueLessonId());

        $path->update(['type' => LearningPathType::Test]);

        $this->assertSame([], $ownPaths());
        $this->assertNull($continueLessonId());
        $this->actingAs($user)->get(route('learning-paths.index'))
            ->assertInertia(fn (Assert $page) => $page->where('unfinishedPaths', []));
    }
}
