<?php

use App\Http\Controllers\Admin\BotController as AdminBotController;
use App\Http\Controllers\Admin\ExerciseController as AdminExerciseController;
use App\Http\Controllers\Admin\LearningPathController as AdminLearningPathController;
use App\Http\Controllers\Admin\LessonController as AdminLessonController;
use App\Http\Controllers\Admin\MessengerController as AdminMessengerController;
use App\Http\Controllers\Admin\MetricsController as AdminMetricsController;
use App\Http\Controllers\Admin\ScriptedDialogueController as AdminScriptedDialogueController;
use App\Http\Controllers\Admin\ScriptedLineController as AdminScriptedLineController;
use App\Http\Controllers\Admin\SettingsController as AdminSettingsController;
use App\Http\Controllers\Admin\TranscriptionController as AdminTranscriptionController;
use App\Http\Controllers\Admin\UserController as AdminUserController;
use App\Http\Controllers\Admin\VitalsController as AdminVitalsController;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::middleware(['auth', 'admin', 'admin.visitor-restrict'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/', fn () => Inertia::render('Admin/Index'))->name('index');
    Route::get('users', [AdminUserController::class, 'index'])->name('users.index');
    Route::get('vitals', [AdminVitalsController::class, 'index'])->name('vitals.index');

    Route::prefix('metrics')->name('metrics.')->controller(AdminMetricsController::class)->group(function () {
        Route::get('/admin', 'adminRequests')->name('admin');
        Route::get('/user', 'userRequests')->name('user');
    });

    Route::prefix('settings')->name('settings.')->controller(AdminSettingsController::class)->group(function () {
        Route::get('/', 'edit')->name('edit');
        Route::put('/', 'update')->name('update');
        Route::put('/tutor-bot', 'toggleTutorBot')->name('tutor-bot');
        Route::put('/marquee', 'updateMarqueeWords')->name('marquee');
    });

    Route::resource('lessons', AdminLessonController::class)->except('show');
    Route::resource('learning-paths', AdminLearningPathController::class)->except('show');

    Route::name('exercises.')->controller(AdminExerciseController::class)->group(function () {
        Route::prefix('exercises')->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('/{exercise}/edit', 'edit')->name('edit');
            Route::put('/{exercise}', 'update')->name('update');
            Route::delete('/{exercise}', 'destroy')->name('destroy');
        });

        Route::prefix('lessons/{lesson}/exercises')->group(function () {
            Route::get('/create', 'create')->name('create');
            Route::post('/', 'store')->name('store');
        });
    });

    Route::post('transcriptions', AdminTranscriptionController::class)->name('transcriptions.store');

    Route::resource('bots', AdminBotController::class)->except('show');
    Route::resource('scripted-dialogues', AdminScriptedDialogueController::class)->except('show');
    Route::resource('scripted-lines', AdminScriptedLineController::class)->except('show');
    Route::resource('messengers', AdminMessengerController::class)->except('show');
});
