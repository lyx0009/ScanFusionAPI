<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('archived_departments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('original_department_id');
            $table->string('department_code', 20);
            $table->string('department_name', 255);
            $table->text('description')->nullable();
            $table->string('head_name', 255)->nullable();
            $table->unsignedInteger('instructors_count')->default(0)->nullable();
            $table->unsignedInteger('students_count')->default(0)->nullable();
            $table->unsignedInteger('subjects_count')->default(0)->nullable();
            $table->dateTime('original_created_at')->nullable();
            $table->dateTime('archived_at')->nullable()->useCurrent();
            $table->unsignedBigInteger('archived_by')->nullable();
            $table->string('archived_by_name', 255)->nullable();
            $table->text('archive_reason')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('archived_departments');
    }
};
