<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('student_id', 20)->nullable();
            $table->string('year_level', 20)->nullable();
            $table->string('section', 10)->nullable();
            $table->string('school_year', 20)->nullable();
            $table->unique('student_id', 'users_student_id_unique');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique('users_student_id_unique');
            $table->dropColumn([
                'student_id',
                'year_level',
                'section',
                'school_year',
            ]);
        });
    }
};
