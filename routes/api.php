<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\SuperAdmin\DepartmentController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\SuperAdmin\ProgramChairController;
use App\Http\Controllers\Api\SuperAdmin\InstructorController;
use App\Http\Controllers\Api\SuperAdmin\DepartmentSectionController;
use App\Http\Controllers\Api\SuperAdmin\StudentController;
use App\Http\Controllers\Api\SuperAdmin\SettingsController;
use App\Http\Controllers\Api\StudentArchiveController;

Route::post('/login', [AuthController::class, 'login'])
    ->middleware('throttle:5,1');

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/me', [AuthController::class, 'me']);
    Route::get(
        'program-chair/archived-students',
        [StudentArchiveController::class, 'programChairIndex'],
    );

    Route::prefix('admin')
        ->middleware('superadmin')
        ->group(function () {
            Route::get('/me', [AuthController::class, 'me']);

            Route::apiResource('departments', 
            DepartmentController::class)
                ->only(['index', 'store', 'show', 'update']);
                
            Route::apiResource('program-chairs', 
            ProgramChairController::class)
                ->parameters(['program-chairs' => 'programChair']);

            Route::apiResource('instructors', InstructorController::class)
                ->parameters(['instructors' => 'instructor']);
                
            Route::apiResource('department-sections', DepartmentSectionController::class)
                ->parameters(['department-sections' => 'departmentSection']); 

            Route::apiResource('students', StudentController::class)
                ->parameters(['students' => 'student']);

            Route::get('settings', [SettingsController::class, 'show']);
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
