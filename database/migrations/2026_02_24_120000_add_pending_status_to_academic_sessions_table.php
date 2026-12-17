<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // SQLite has no MySQL ENUM/MODIFY syntax. Its test schema already
        // stores this value as a string, so only alter the live MySQL column.
        if (Schema::getConnection()->getDriverName() !== 'mysql') {
            return;
        }

        DB::statement("
            ALTER TABLE academic_sessions
            MODIFY status ENUM('pending', 'current', 'completed')
            NOT NULL DEFAULT 'pending'
        ");
    }

    public function down(): void
    {
        if (Schema::getConnection()->getDriverName() !== 'mysql') {
            return;
        }

        DB::statement("
            UPDATE academic_sessions
            SET status = 'completed'
            WHERE status = 'pending'
        ");

        DB::statement("
            ALTER TABLE academic_sessions
            MODIFY status ENUM('current', 'completed')
            NOT NULL DEFAULT 'completed'
        ");
    }
};
