<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('qr_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('topic_id')->unique()->constrained('syllabus')->cascadeOnDelete();
            $table->string('qr_path', 255)->nullable();
            $table->string('token', 64)->unique();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('qr_codes');
    }
};
