<?php

namespace App\Http\Controllers;

use App\Models\LearningPath;
use App\Models\Lesson;
use App\Services\ProgressService;
use Illuminate\Http\Request;
use Inertia\Inertia;

class LessonController extends Controller
{
    public function __construct(private readonly ProgressService $progressService) {}

    /**
     * A lesson only in paths the user cannot see is a 404
     * (Lesson::isVisibleTo). A finished lesson shows its summary; otherwise the user is sent to its
     * earliest exercise they have not completed, which for a guest is simply
     * the first. A lesson with no exercises has nothing to show, so it sends
     * the user back. Whether the lesson is finished is decided by
     * ProgressService::isLessonComplete().
     */
    public function show(Request $request, Lesson $lesson)
    {
        abort_unless($lesson->isVisibleTo($request->user()), 404);

        $firstExerciseId = Lesson::firstExerciseIdIn($lesson->getKey());

        if ($firstExerciseId === null) {
            return redirect()->back();
        }

        $user = $request->user();

        if ($this->progressService->isLessonComplete($lesson, $user)) {
            return Inertia::render('Lesson/Show', ['lesson' => $lesson]);
        }

        return redirect()->route('exercise.show', $user ? $lesson->firstIncompleteExerciseId($user) : $firstExerciseId);
    }

    /**
     * The congrats screen shown right after a lesson's last exercise is
     * completed. $request carries the learning path the lesson was finished
     * in, which is what decides where the "continue" button on that screen
     * goes (ProgressService::nextExerciseIdAfterLesson()): the next lesson's
     * first exercise, or the path itself once there is no next lesson. A
     * lesson the user cannot see is a 404, as in show(), and a path they
     * cannot see is treated as none given, so neither leaks hidden content.
     */
    public function complete(Lesson $lesson, Request $request)
    {
        abort_unless($lesson->isVisibleTo($request->user()), 404);

        $learningPath = $request->integer('learningPath')
            ? LearningPath::query()->visibleTo($request->user())->find($request->integer('learningPath'))
            : null;

        return Inertia::render('Lesson/Complete', [
            'lessonName' => $lesson->name,
            'nextExerciseId' => $this->progressService->nextExerciseIdAfterLesson($lesson, $learningPath),
            'learningPathId' => $learningPath?->id,
        ]);
    }

    /**
     * Wipes this user's progress on the lesson and sends them to its first
     * exercise; ProgressService::resetLesson() removes the completions and
     * keeps the stats caches in step with them. A lesson with no exercises
     * sends the user back, as show() does, and one the user cannot see is a
     * 404.
     */
    public function restart(Request $request, Lesson $lesson)
    {
        abort_unless($lesson->isVisibleTo($request->user()), 404);

        $this->progressService->resetLesson($request->user(), $lesson);

        $firstExerciseId = Lesson::firstExerciseIdIn($lesson->getKey());

        return $firstExerciseId === null
            ? redirect()->back()
            : redirect()->route('exercise.show', $firstExerciseId);
    }
}
