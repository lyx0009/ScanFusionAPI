<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_archived')->default(false)->after('status');
            $table->timestamp('archived_at')->nullable()->after('is_archived');
            $table->foreignId('archived_by')
                ->nullable()
                ->after('archived_at')
                ->constrained('users')
                ->nullOnDelete();
            $table->string('archive_reason', 20)
                ->default('inactive')
                ->after('archived_by');

            $table->index(
                ['role', 'is_archived', 'status'],
                'users_role_archive_status_index',
            );
            $table->index('archived_at', 'users_archived_at_index');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['archived_by']);
            $table->dropIndex('users_role_archive_status_index');
            $table->dropIndex('users_archived_at_index');
            $table->dropColumn([
                'is_archived',
                'archived_at',
                'archived_by',
                'archive_reason',
            ]);
        });
    }
};
