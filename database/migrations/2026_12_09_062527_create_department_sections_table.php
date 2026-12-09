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
        Schema::create('department_sections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('department_id')
                ->constrained('departments')
                ->restrictOnDelete();
            $table->enum('year_level', [
                '1st Year',
                '2nd Year',
                '3rd Year',
                '4th Year',
            ]);
            $table->string('sections', 100);
            $table->timestamps();
            $table->unique(
                ['department_id', 'year_level'],
                'department_sections_department_year_unique',
            );
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('department_sections');
    }
};
