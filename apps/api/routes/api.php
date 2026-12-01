<?php

use App\Http\Controllers\API\AuthController;
use App\Http\Controllers\API\DashboardController;
use App\Http\Controllers\API\ExerciseController;
use App\Http\Controllers\API\GymRalphController;
use App\Http\Controllers\API\JournalController;
use App\Http\Controllers\API\JournalImageController;
use App\Http\Controllers\API\WorkoutController;
use App\Http\Controllers\API\WorkoutEntryController;
use App\Http\Controllers\API\WorkoutTemplateController;
use Illuminate\Support\Facades\Route;

Route::post('login', [AuthController::class, 'login'])
    ->middleware('throttle:login')
    ->name('auth.login');

Route::middleware('auth:sanctum')->group(function () {
    Route::get('user', [AuthController::class, 'user'])->name('auth.user');
    Route::post('logout', [AuthController::class, 'logout'])->name('auth.logout');

    Route::get('dashboard', DashboardController::class)->name('dashboard.show');

    Route::apiResource('exercises', ExerciseController::class)
        ->only(['index', 'show']);

    Route::apiResource('journals', JournalController::class);

    Route::get('gallery-images', [JournalImageController::class, 'gallery'])
        ->name('gallery-images.index');
    Route::get('journals/{journal}/images', [JournalImageController::class, 'index'])
        ->name('journals.images.index');
    Route::post('journals/{journal}/images', [JournalImageController::class, 'store'])
        ->name('journals.images.store');
    Route::post('journal-images/by-date', [JournalImageController::class, 'storeForDate'])
        ->name('journal-images.store-for-date');
    Route::get('journal-images/{journalImage}', [JournalImageController::class, 'show'])
        ->name('journal-images.show');
    Route::delete('journal-images/{journalImage}', [JournalImageController::class, 'destroy'])
        ->name('journal-images.destroy');

    Route::apiResource('workouts', WorkoutController::class);
    Route::get('workouts/{workout}/entries', [WorkoutEntryController::class, 'byWorkout'])
        ->name('workouts.entries.index');
    Route::patch('workouts/{workout}/entries/complete', [WorkoutEntryController::class, 'completeAll'])
        ->name('workouts.entries.complete');

    Route::post('workout-entries', [WorkoutEntryController::class, 'store'])
        ->name('workout-entries.store');
    Route::get('workout-entries/{workout_entry}', [WorkoutEntryController::class, 'show'])
        ->name('workout-entries.show');
    Route::match(['put', 'patch'], 'workout-entries/{workout_entry}', [WorkoutEntryController::class, 'update'])
        ->name('workout-entries.update');
    Route::delete('workout-entries/{workout_entry}', [WorkoutEntryController::class, 'destroy'])
        ->name('workout-entries.destroy');

    Route::get('templates', [WorkoutTemplateController::class, 'index'])
        ->name('templates.index');
    Route::post('templates', [WorkoutTemplateController::class, 'store'])
        ->name('templates.store');
    Route::post('templates/{template}/apply', [WorkoutTemplateController::class, 'apply'])
        ->name('templates.apply');
    Route::delete('templates/{template}', [WorkoutTemplateController::class, 'destroy'])
        ->name('templates.destroy');
    Route::post('workouts/{workout}/save-as-template', [WorkoutTemplateController::class, 'saveFromWorkout'])
        ->name('workouts.save-as-template');

    Route::get('integrations/chatgpt/programme', [WorkoutTemplateController::class, 'index'])
        ->middleware('abilities:mcp:read')
        ->name('integrations.chatgpt.programme');
    Route::post('integrations/chatgpt/workouts', [WorkoutController::class, 'store'])
        ->middleware('abilities:mcp:write')
        ->name('integrations.chatgpt.workouts.store');

    Route::prefix('integrations/chatgpt')->group(function () {
        Route::post('templates', [GymRalphController::class, 'createTemplate'])->middleware('abilities:mcp:write');
        Route::patch('templates/{template}', [GymRalphController::class, 'updateTemplate'])->middleware('abilities:mcp:write');
        Route::delete('templates/{template}', [GymRalphController::class, 'deleteTemplate'])->middleware('abilities:mcp:write');
        Route::get('field-notes', [GymRalphController::class, 'fieldNotes'])->middleware('abilities:mcp:read');
        Route::post('field-notes', [GymRalphController::class, 'appendFieldNote'])->middleware('abilities:mcp:write');
        Route::get('workouts', [GymRalphController::class, 'workoutHistory'])->middleware('abilities:mcp:read');
        Route::get('workouts/{workout}', [GymRalphController::class, 'workout'])->middleware('abilities:mcp:read');
        Route::post('workouts/v2', [GymRalphController::class, 'submitWorkout'])->middleware('abilities:mcp:write');
        Route::patch('workouts/{workout}', [GymRalphController::class, 'updateWorkout'])->middleware('abilities:mcp:write');
        Route::post('exercises/resolve', [GymRalphController::class, 'resolveExercises'])->middleware('abilities:mcp:read');
        Route::put('exercise-aliases', [GymRalphController::class, 'registerExerciseAlias'])->middleware('abilities:mcp:write');
        Route::get('exercises/{exercise}/history', [GymRalphController::class, 'exerciseHistory'])->middleware('abilities:mcp:read');
        Route::post('measurements', [GymRalphController::class, 'recordMeasurement'])->middleware('abilities:mcp:write');
        Route::get('measurements', [GymRalphController::class, 'measurementHistory'])->middleware('abilities:mcp:read');
        Route::put('daily-activity', [GymRalphController::class, 'recordActivity'])->middleware('abilities:mcp:write');
        Route::get('daily-activity', [GymRalphController::class, 'activityHistory'])->middleware('abilities:mcp:read');
    });
});
