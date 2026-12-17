<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('archived_syllabus', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('original_subject_id');
            $table->string('subject_code', 20);
            $table->string('subject_name', 150);
            $table->foreignId('instructor_id')->constrained('users')->cascadeOnDelete();
            $table->string('instructor_name', 255)->nullable();
            $table->dateTime('archived_at')->nullable()->useCurrent();
            $table->string('archived_from_year', 20)->nullable();
            $table->string('archived_from_semester', 50)->nullable();
            $table->string('archived_from_section', 10)->nullable();
            $table->string('archived_from_year_level', 20)->nullable();
            $table->json('syllabus_data');
            $table->unsignedInteger('total_weeks')->default(0)->nullable();
            $table->unsignedInteger('total_materials')->default(0)->nullable();
            $table->string('google_drive_folder_id', 255)->nullable();
            $table->string('google_drive_folder_url', 500)->nullable();
            $table->enum('google_drive_backup_status', ['pending', 'in_progress', 'completed', 'failed'])
                ->default('pending')
                ->nullable();
            $table->dateTime('google_drive_backup_at')->nullable();
            $table->text('google_drive_error')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('archived_syllabus');
    }
};
