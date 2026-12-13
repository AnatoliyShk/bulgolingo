<?php

use App\Http\Controllers\ExerciseController;
use App\Http\Controllers\LearningPathController;
use App\Http\Controllers\LessonController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\StatsController;
use App\Http\Controllers\TutorController;
use App\Http\Controllers\WelcomeController;
use Illuminate\Support\Facades\Route;

Route::get('/', WelcomeController::class);

/*
 * The tutor is public because it answers visitors who have not signed up yet,
 * which is the whole point of it sitting on the welcome page. What keeps it
 * from being a way to spend the app's model budget is the per-viewer cap and
 * the admin switch the controller checks before reaching a provider.
 */
Route::post('/tutor', [TutorController::class, 'ask'])
    ->middleware('throttle:tutor-bot')
    ->name('tutor.ask');

Route::prefix('profile')->controller(ProfileController::class)->group(function () {
    Route::middleware('auth')->group(function () {
        Route::get('/', 'show')->middleware('verified')->name('dashboard');
        Route::patch('/', 'update')->name('profile.update');
        Route::delete('/', 'destroy')->name('profile.destroy');
        Route::get('/edit', 'edit')->name('profile.edit');
        Route::post('/avatar', 'updateAvatar')->name('profile.avatar.update');
        Route::delete('/avatar', 'destroyAvatar')->name('profile.avatar.destroy');
    });

    /*
     * Anyone's profile by id, with the owner-only blocks left off. Constrained to
     * digits so it cannot swallow /profile/edit or /profile/avatar, whatever order
     * the routes happen to be registered in.
     */
    Route::get('/{user}', 'publicShow')->whereNumber('user')->name('profile.public');
});

Route::prefix('learning-paths')->name('learning-paths.')->controller(LearningPathController::class)->group(function () {
    Route::get('/', 'index')->middleware('throttle:learning-path-search')->name('index');

    Route::middleware('auth')->group(function () {
        Route::get('/in-progress', 'inProgress')->name('in-progress');
        Route::get('/finished', 'finished')->name('finished');
    });

    Route::middleware(['auth', 'verified'])->group(function () {
        Route::get('/{learningPath}', 'show')->whereNumber('learningPath')->name('show');
        Route::post('/{learningPath}/start', 'start')->whereNumber('learningPath')->name('start');
        Route::post('/{learningPath}/restart', 'restart')->whereNumber('learningPath')->name('restart');
    });
});

Route::get('/stats', [StatsController::class, 'show'])
    ->middleware(['auth', 'verified', 'throttle:stats-view'])
    ->name('stats.show');

Route::prefix('exercise')->name('exercise.')->controller(ExerciseController::class)->where(['exercise' => '[0-9]+'])->group(function () {
    Route::get('/{exercise}', 'show')->name('show');
    Route::post('/{exercise}/complete', 'complete')
        ->middleware(['auth', 'throttle:exercise-completion'])
        ->name('complete');
});

Route::prefix('lesson')->name('lesson.')->controller(LessonController::class)->where(['lesson' => '[0-9]+'])->group(function () {
    Route::get('/{lesson}', 'show')->name('show');

    Route::middleware('auth')->group(function () {
        Route::get('/{lesson}/complete', 'complete')->name('complete');
        Route::post('/{lesson}/restart', 'restart')->name('restart');
    });
});

require __DIR__.'/admin.php';
require __DIR__.'/auth.php';
