<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('blocked_enrollments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_id')
                ->constrained('users')
                ->cascadeOnDelete();
            $table->foreignId('subject_id')
                ->constrained('subjects')
                ->cascadeOnDelete();
            $table->timestamp('blocked_at')->useCurrent();
            $table->foreignId('blocked_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();
            $table->string('reason', 255)->nullable();

            $table->unique(
                ['student_id', 'subject_id'],
                'blocked_enrollments_student_subject_unique',
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('blocked_enrollments');
    }
};