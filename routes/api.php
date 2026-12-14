<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ProgramChair\StudentController as ProgramChairStudentController;
use App\Http\Controllers\Api\ProgramChair\SubjectController as ProgramChairSubjectController;
use App\Http\Controllers\Api\ProgramChair\SubjectEnrollmentController;
use App\Http\Controllers\Api\ProgramChair\GoogleAuthController;
use App\Http\Controllers\Api\StudentArchiveController;
use App\Http\Controllers\Api\SuperAdmin\DepartmentController;
use App\Http\Controllers\Api\SuperAdmin\DepartmentSectionController;
use App\Http\Controllers\Api\SuperAdmin\InstructorController;
use App\Http\Controllers\Api\SuperAdmin\ProgramChairController;
use App\Http\Controllers\Api\SuperAdmin\SettingsController;
use App\Http\Controllers\Api\SuperAdmin\StudentController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::post('/login', [AuthController::class, 'login'])
    ->middleware('throttle:5,1');

Route::post('program-chair/auth/google',[GoogleAuthController::class, 'login'],)   
    ->middleware('throttle:5,1');    

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/me', [AuthController::class, 'me']);

    Route::get(
        'program-chair/archived-students',
        [StudentArchiveController::class, 'programChairIndex'],
    );

    Route::prefix('program-chair')
        ->middleware('programchair')
        ->group(function () {
            Route::get(
                'sections',
                [ProgramChairSubjectController::class, 'sectionOptions'],
            );

            Route::apiResource(
                'students',
                ProgramChairStudentController::class,
            )
                ->only(['index', 'store', 'show', 'update'])
                ->parameters(['students' => 'student']);

            Route::get(
                'instructors',
                [ProgramChairSubjectController::class, 'instructors'],
            );

            Route::apiResource('subjects', ProgramChairSubjectController::class)
                ->parameters(['subjects' => 'subject']);

            Route::get(
                'students/{student}/enrollments',
                [SubjectEnrollmentController::class, 'index'],
            );

            Route::put(
                'students/{student}/subjects/{subject}/access',
                [SubjectEnrollmentController::class, 'updateAccess'],
            );
        });

    Route::prefix('admin')
        ->middleware('superadmin')
        ->group(function () {
            Route::get('/me', [AuthController::class, 'me']);

            Route::apiResource('departments', DepartmentController::class)
                ->only(['index', 'store', 'show', 'update']);

            Route::apiResource('program-chairs', ProgramChairController::class)
                ->parameters(['program-chairs' => 'programChair']);

            Route::apiResource('instructors', InstructorController::class)
                ->parameters(['instructors' => 'instructor']);

            Route::apiResource(
                'department-sections',
                DepartmentSectionController::class,
            )
                ->parameters(['department-sections' => 'departmentSection']);

            Route::apiResource('students', StudentController::class)
                ->parameters(['students' => 'student']);

            Route::get('settings', [SettingsController::class, 'show']);
            Route::get('settings/summary', [SettingsController::class, 'summary']);
            Route::put('settings', [SettingsController::class, 'update']);

            Route::get(
                'student-archives/inactive',
                [StudentArchiveController::class, 'inactive'],
            );
            Route::get(
                'student-archives/stats',
                [StudentArchiveController::class, 'stats'],
            );
            Route::get(
                'student-archives',
                [StudentArchiveController::class, 'index'],
            );
            Route::post(
                'student-archives/bulk',
                [StudentArchiveController::class, 'bulkArchive'],
            );
            Route::post(
                'students/{student}/archive',
                [StudentArchiveController::class, 'archive'],
            );
            Route::post(
                'students/{student}/restore',
                [StudentArchiveController::class, 'restore'],
            );
        });
});

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');