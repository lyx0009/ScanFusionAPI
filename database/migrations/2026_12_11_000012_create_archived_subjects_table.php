<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('archived_subjects', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('original_subject_id');
            $table->string('subject_code', 20);
            $table->string('subject_name', 255);
            $table->text('description')->nullable();
            $table->unsignedInteger('units')->default(3)->nullable();
            $table->unsignedBigInteger('instructor_id')->nullable();
            $table->string('instructor_name', 255)->nullable();
            $table->unsignedBigInteger('department_id')->nullable();
            $table->string('department_code', 20)->nullable();
            $table->string('department_name', 255)->nullable();
            $table->string('year_level', 20)->nullable();
            $table->string('semester', 50)->nullable();
            $table->string('school_year', 20)->nullable();
            $table->unsignedInteger('enrollment_count')->default(0)->nullable();
            $table->dateTime('original_created_at')->nullable();
            $table->dateTime('archived_at')->nullable()->useCurrent();
            $table->unsignedBigInteger('archived_by')->nullable();
            $table->string('archived_by_name', 255)->nullable();
            $table->text('archive_reason')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('archived_subjects');
    }
};
