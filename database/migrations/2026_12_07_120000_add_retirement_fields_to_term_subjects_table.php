<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        if (!Schema::hasTable('term_subjects')) {
            return;
        }

        Schema::table('term_subjects', function (Blueprint $table) {
            if (!Schema::hasColumn('term_subjects', 'is_active')) {
                $table->boolean('is_active')->default(true);
            }

            if (!Schema::hasColumn('term_subjects', 'retired_at')) {
                $table->timestamp('retired_at')->nullable();
            }

            if (!Schema::hasColumn('term_subjects', 'retired_by_user_id')) {
                $table->foreignId('retired_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('term_subjects')) {
            return;
        }

        if (Schema::hasColumn('term_subjects', 'retired_by_user_id')) {
            Schema::table('term_subjects', function (Blueprint $table) {
                $table->dropConstrainedForeignId('retired_by_user_id');
            });
        }

        $columns = collect(['is_active', 'retired_at'])
            ->filter(fn ($column) => Schema::hasColumn('term_subjects', $column))
            ->values()
            ->all();
        if (!empty($columns)) {
            Schema::table('term_subjects', function (Blueprint $table) use ($columns) {
                $table->dropColumn($columns);
            });
        }
    }
};
