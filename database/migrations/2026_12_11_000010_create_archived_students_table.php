<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('archived_students', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('original_user_id');
            $table->string('student_id', 20);
            $table->string('first_name', 100);
            $table->string('middle_name', 100)->nullable();
            $table->string('last_name', 100);
            $table->string('google_email', 255);
            $table->unsignedBigInteger('department_id')->nullable();
            $table->string('department_code', 20)->nullable();
            $table->string('department_name', 255)->nullable();
            $table->string('year_level', 20)->nullable();
            $table->string('section', 10)->nullable();
            $table->string('school_year', 20)->nullable();
            $table->enum('status', ['active', 'inactive'])->default('inactive')->nullable();
            $table->string('phone', 20)->nullable();
            $table->dateTime('original_created_at')->nullable();
            $table->dateTime('archived_at')->nullable()->useCurrent();
            $table->unsignedBigInteger('archived_by')->nullable();
            $table->string('archived_by_name', 255)->nullable();
            $table->text('archive_reason')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('archived_students');
    }
};
