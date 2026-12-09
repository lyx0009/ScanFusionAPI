<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('settings', function (Blueprint $table) {
            $table->id();
            $table->string('setting_key', 50)->unique();
            $table->string('setting_value', 255);
            $table->text('description')->nullable();
            $table->timestamp('updated_at')
                ->useCurrent()
                ->useCurrentOnUpdate();
        });

        $currentYear = now()->year;
        $schoolYear = $currentYear.'-'.($currentYear + 1);
        $now = now();

        DB::table('settings')->insert([
            [
                'setting_key' => 'default_school_year',
                'setting_value' => $schoolYear,
                'description' => 'Default school year for new students and subjects.',
                'updated_at' => $now,
            ],
            [
                'setting_key' => 'default_semester',
                'setting_value' => '1st Semester',
                'description' => 'Default semester for the current school year.',
                'updated_at' => $now,
            ],
        ]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('settings');
    }
};
