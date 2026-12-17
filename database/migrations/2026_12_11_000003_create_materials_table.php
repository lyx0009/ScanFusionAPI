<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('materials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('topic_id')->constrained('syllabus')->cascadeOnDelete();
            $table->string('file_path', 255)->nullable();
            $table->enum('type', ['pdf', 'ppt', 'video']);
            $table->string('label', 100)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('materials');
    }
};
