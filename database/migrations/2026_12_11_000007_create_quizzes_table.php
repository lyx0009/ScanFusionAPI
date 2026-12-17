<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quizzes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('topic_id')->constrained('syllabus')->cascadeOnDelete();
            $table->text('question');
            $table->enum('type', ['mcq', 'truefalse', 'identification'])->default('mcq');
            $table->string('choice_a', 255)->default('');
            $table->string('choice_b', 255)->default('');
            $table->string('choice_c', 255)->default('');
            $table->string('choice_d', 255)->default('');
            $table->string('correct_answer', 255);
            $table->text('explanation')->nullable();
            $table->enum('difficulty', ['easy', 'medium', 'hard'])->default('medium')->nullable();
            $table->timestamp('created_at')->nullable()->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('quizzes');
    }
};
