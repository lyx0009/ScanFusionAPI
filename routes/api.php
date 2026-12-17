<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\Instructor\ArchivedSyllabusController;
use App\Http\Controllers\Api\Instructor\AvailabilityController;
use App\Http\Controllers\Api\Instructor\DashboardController as InstructorDashboardController;
use App\Http\Controllers\Api\Instructor\GoogleAuthController as InstructorGoogleAuthController;
use App\Http\Controllers\Api\Instructor\MaterialController;
use App\Http\Controllers\Api\Instructor\SubjectController as InstructorSubjectController;
use App\Http\Controllers\Api\Instructor\SyllabusController;
use App\Http\Controllers\Api\ProgramChair\GoogleAuthController;
use App\Http\Controllers\Api\ProgramChair\ImportController as ProgramChairImportController;
use App\Http\Controllers\Api\ProgramChair\StudentController as ProgramChairStudentController;
use App\Http\Controllers\Api\ProgramChair\SubjectController as ProgramChairSubjectController;
use App\Http\Controllers\Api\ProgramChair\SubjectEnrollmentController;
use App\Http\Controllers\Api\Student\ConsultationController as StudentConsultationController;
use App\Http\Controllers\Api\Student\DashboardController as StudentDashboardController;
use App\Http\Controllers\Api\Student\GoogleAuthController as StudentGoogleAuthController;
use App\Http\Controllers\Api\Student\InstructorController as StudentInstructorController;
use App\Http\Controllers\Api\Student\ProgressController as StudentProgressController;
use App\Http\Controllers\Api\Student\QuizController as StudentQuizController;
use App\Http\Controllers\Api\Student\SubjectController as StudentSubjectController;
use App\Http\Controllers\Api\Student\TopicController as StudentTopicController;
use App\Http\Controllers\Api\StudentArchiveController;
use App\Http\Controllers\Api\SuperAdmin\DepartmentController;
use App\Http\Controllers\Api\SuperAdmin\DepartmentSectionController;
use App\Http\Controllers\Api\SuperAdmin\InstructorController;
use App\Http\Controllers\Api\SuperAdmin\ProgramChairController;
use App\Http\Controllers\Api\SuperAdmin\SettingsController;
use App\Http\Controllers\Api\SuperAdmin\ImportController as SuperAdminImportController;
use App\Http\Controllers\Api\SuperAdmin\StudentController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::post('/login', [AuthController::class, 'login'])
    ->middleware('throttle:5,1');

Route::post('program-chair/auth/google', [GoogleAuthController::class, 'login'])
    ->middleware('throttle:5,1');

Route::post('instructor/auth/google', [InstructorGoogleAuthController::class, 'login'])
    ->middleware('throttle:5,1');

Route::post('student/auth/google', [StudentGoogleAuthController::class, 'login'])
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

            Route::post('import/subjects', [ProgramChairImportController::class, 'importSubjects']);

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

    Route::prefix('instructor')
        ->middleware('instructor')
        ->group(function () {
            Route::get('dashboard', [InstructorDashboardController::class, 'index']);

            Route::get('subjects', [InstructorSubjectController::class, 'index']);
            Route::get('subjects/{subject}', [InstructorSubjectController::class, 'show']);

            Route::get('subjects/{subject}/topics', [SyllabusController::class, 'index']);
            Route::post('subjects/{subject}/topics', [SyllabusController::class, 'store']);
            Route::post('subjects/{subject}/syllabus/parse', [SyllabusController::class, 'parse']);
            Route::patch('subjects/{subject}/topics/{topicId}', [SyllabusController::class, 'update']);
            Route::delete('subjects/{subject}/topics/{topicId}', [SyllabusController::class, 'destroy']);
            Route::patch('subjects/{subject}/topics/{topicId}/lock', [SyllabusController::class, 'toggleLock']);
            Route::patch('subjects/{subject}/topics/week/lock', [SyllabusController::class, 'lockWeek']);

            Route::get('subjects/{subject}/topics/{topicId}/materials', [MaterialController::class, 'index']);
            Route::post('subjects/{subject}/topics/{topicId}/materials', [MaterialController::class, 'store']);
            Route::post('subjects/{subject}/topics/{topicId}/materials/upload', [MaterialController::class, 'upload']);
            Route::get('subjects/{subject}/topics/{topicId}/materials/{materialId}/download', [MaterialController::class, 'download']);
            Route::delete('subjects/{subject}/topics/{topicId}/materials/{materialId}', [MaterialController::class, 'destroy']);

            Route::get('archived-syllabus', [ArchivedSyllabusController::class, 'index']);
            Route::get('archived-syllabus/{archiveId}', [ArchivedSyllabusController::class, 'show']);
            Route::delete('archived-syllabus/{archiveId}', [ArchivedSyllabusController::class, 'destroy']);

            Route::get('availability', [AvailabilityController::class, 'index']);
            Route::post('availability', [AvailabilityController::class, 'store']);
            Route::patch('availability/{slotId}', [AvailabilityController::class, 'update']);
            Route::delete('availability/{slotId}', [AvailabilityController::class, 'destroy']);
        });

    Route::prefix('student')
        ->middleware('student')
        ->group(function () {
            Route::get('dashboard', [StudentDashboardController::class, 'index']);

            Route::get('subjects', [StudentSubjectController::class, 'index']);
            Route::get('subjects/{subject}', [StudentSubjectController::class, 'show']);

            Route::post('scan', [StudentTopicController::class, 'scan']);
            Route::get('topics/{topicId}', [StudentTopicController::class, 'show']);
            Route::get('topics/{topicId}/materials/{materialId}/download', [StudentTopicController::class, 'downloadMaterial']);

            Route::get('progress', [StudentProgressController::class, 'index']);

            Route::get('instructors', [StudentInstructorController::class, 'index']);

            Route::get('consultations', [StudentConsultationController::class, 'index']);
            Route::get('consultations/{instructorId}/slots', [StudentConsultationController::class, 'slots']);

            Route::post('quizzes/generate', [StudentQuizController::class, 'generate']);
            Route::post('quizzes/submit', [StudentQuizController::class, 'submit']);
            Route::get('quizzes/attempts', [StudentQuizController::class, 'attempts']);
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

            Route::post('import/students', [SuperAdminImportController::class, 'importStudents']);
            Route::post('import/instructors', [SuperAdminImportController::class, 'importInstructors']);
            Route::post('import/program-chairs', [SuperAdminImportController::class, 'importProgramChairs']);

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
