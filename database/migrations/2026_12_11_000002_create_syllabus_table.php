<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('syllabus', function (Blueprint $table) {
            $table->id();
            $table->foreignId('subject_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('week_number');
            $table->string('week_label', 20)->nullable();
            $table->string('topic_title', 200);
            $table->text('summary')->nullable();
            $table->text('instructor_summary')->nullable();
            $table->text('objectives')->nullable();
            $table->text('study_instructions')->nullable();
            $table->text('key_concepts')->nullable();
            $table->boolean('is_locked')->default(true);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('syllabus');
    }
};
