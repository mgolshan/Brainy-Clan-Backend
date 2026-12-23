<?php

use App\Modules\Lessons\Http\Controllers\LessonController;
use App\Modules\Lessons\Http\Controllers\MemberLessonController;
use Illuminate\Support\Facades\Route;

// Loaded under /api/v1 by LessonsServiceProvider (docs/API.md "Lessons").

Route::middleware(['auth:sanctum', 'throttle:api', 'family'])->group(function () {
    Route::get('lesson-categories', [LessonController::class, 'categories'])->name('api.v1.lesson-categories.index');
    Route::get('lesson-categories/{category}/lessons', [LessonController::class, 'index'])->whereNumber('category')->name('api.v1.lesson-categories.lessons');
    Route::get('lessons/featured', [LessonController::class, 'featured'])->name('api.v1.lessons.featured');
    Route::get('lessons/{lesson}', [LessonController::class, 'show'])->whereNumber('lesson')->name('api.v1.lessons.show');
    Route::post('lessons/{lesson}/start', [LessonController::class, 'start'])->whereNumber('lesson')->name('api.v1.lessons.start');

    // Family admins, or the member themself (checked in the Action).
    Route::get('family/members/{member}/lessons', [MemberLessonController::class, 'index'])->whereNumber('member')->name('api.v1.family.members.lessons');
});
