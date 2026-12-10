<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subjects', function (Blueprint $table) {
            $table->id();
            $table->string('subject_code', 20);
            $table->string('subject_name', 150);
            $table->foreignId('department_id')
                ->constrained()
                ->cascadeOnDelete();
            $table->string('year_level', 20);
            $table->string('section', 10);
            $table->string('semester', 20);
            $table->unsignedTinyInteger('units');
            $table->foreignId('instructor_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->text('description')->nullable();
            $table->string('school_year', 20);
            $table->timestamps();

            $table->unique(
                [
                    'subject_code',
                    'department_id',
                    'year_level',
                    'section',
                    'semester',
                    'school_year',
                ],
                'subjects_assignment_unique',
            );
            $table->index(
                ['department_id', 'school_year', 'semester'],
                'subjects_department_term_index',
            );
        });

        Schema::create('enrollments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_id')
                ->constrained('users')
                ->cascadeOnDelete();
            $table->foreignId('subject_id')
                ->constrained('subjects')
                ->cascadeOnDelete();
            $table->string('semester', 20);
            $table->string('school_year', 20)->nullable();
            $table->timestamp('enrolled_at')->useCurrent();

            $table->unique(
                ['student_id', 'subject_id'],
                'enrollments_student_subject_unique',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('enrollments');
        Schema::dropIfExists('subjects');
    }
};