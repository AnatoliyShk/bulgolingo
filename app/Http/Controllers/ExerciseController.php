<?php

namespace App\Http\Controllers;

use App\Enums\ExerciseType;
use App\Models\Exercise;
use App\Models\Language;
use App\Services\ProgressService;
use Illuminate\Http\Request;
use Inertia\Inertia;

class ExerciseController extends Controller
{
    public function __construct(private readonly ProgressService $progressService) {}

    /**
     * The exercise player. An exercise only in paths the user cannot see is a
     * 404 (Exercise::isVisibleTo); a guest plays with nothing completed.
     */
    public function show(Request $request, Exercise $exercise)
    {
        $user = $request->user();

        abort_unless($exercise->isVisibleTo($user), 404);

        $progress = $this->progressService->exerciseProgress($exercise, $user);

        return Inertia::render('Exercise/Show', [
            'exercise' => $exercise->load('images'),
            'exerciseTypes' => ExerciseType::options(),
            'languageOptions' => $user?->isAdmin() ? Language::formOptions() : null,
            'totalExercises' => $progress['total'],
            'completedCount' => $progress['completed'],
        ]);
    }

    /**
     * Completes the exercise for the student and sends them on: to the lesson's
     * next incomplete exercise (Lesson::nextIncompleteExerciseId), to the
     * lesson-complete page once none is left, or to the dashboard when the
     * exercise belongs to no lesson. One the user cannot see is a 404, as in
     * show(). The exercise is loaded by id here rather than by route binding,
     * which would also load its options and word pairs (Exercise::$with):
     * completing an exercise never reads them, and this is the busiest write
     * route.
     *
     * shortcut: the answer is checked in the browser and never sent here, so a
     * script can complete any visible exercise without answering. XP is paid
     * once per exercise ever (ExperienceCountUpdate), which caps the gain at the
     * catalog size. Hiding the answers would not change that, since every type
     * has 2-4 choices and unlimited retries. Upgrade if the leaderboard starts
     * to matter: check answers on the server and pay XP only for a correct
     * first attempt.
     */
    public function complete(Request $request, int $exerciseId)
    {
        $user = $request->user();
        $exercise = Exercise::query()->withoutEagerLoads()->findOrFail($exerciseId);

        abort_unless($exercise->isVisibleTo($user), 404);

        $lesson = $exercise->lessons()->first();

        $this->progressService->completeExercise($user, $exercise, now());

        if (! $lesson) {
            return redirect()->route('dashboard');
        }

        $lessonId = $lesson->id;
        $nextId = $lesson->nextIncompleteExerciseId($user, (int) $lesson->pivot->order);

        if ($nextId) {
            return redirect()->route('exercise.show', $nextId);
        }

        $learningPath = $user->learningPaths()
            ->whereHas('lessons', fn ($q) => $q->where('lessons.id', $lessonId))
            ->first();

        return redirect()->route('lesson.complete', array_filter([
            'lesson' => $lessonId,
            'learningPath' => $learningPath?->id,
        ]));
    }
}
