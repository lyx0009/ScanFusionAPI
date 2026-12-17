<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('google_drive_backups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('archive_id')->constrained('archived_syllabus')->cascadeOnDelete();
            $table->string('original_file_path', 255);
            $table->unsignedInteger('week_number')->nullable();
            $table->string('week_label', 50)->nullable();
            $table->string('google_drive_file_id', 255);
            $table->string('google_drive_file_url', 500);
            $table->string('file_name', 255);
            $table->unsignedBigInteger('file_size_bytes')->nullable();
            $table->string('mime_type', 100)->nullable();
            $table->dateTime('uploaded_at')->nullable()->useCurrent();
            $table->enum('upload_status', ['pending', 'completed', 'failed'])
                ->default('completed')
                ->nullable();
            $table->text('upload_error')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('google_drive_backups');
    }
};
