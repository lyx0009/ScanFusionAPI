<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('quiz_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('student_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('topic_id')->constrained('syllabus')->cascadeOnDelete();
            $table->integer('score')->default(0)->nullable();
            $table->integer('total')->default(0)->nullable();
            $table->enum('difficulty', ['easy', 'medium', 'hard'])->default('medium')->nullable();
            $table->enum('type', ['mcq', 'truefalse', 'identification'])->default('mcq')->nullable();
            $table->timestamp('created_at')->nullable()->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('quiz_attempts');
    }
};
