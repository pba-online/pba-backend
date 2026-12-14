<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('trade_teams')) {
            Schema::table('trade_teams', function (Blueprint $table) {
                if (! Schema::hasColumn('trade_teams', 'review_status')) {
                    $table->string('review_status')->default('pending');
                }
                if (! Schema::hasColumn('trade_teams', 'reviewed_at')) {
                    $table->timestamp('reviewed_at')->nullable();
                }
            });
        }

    }

    public function down(): void
    {
        if (Schema::hasTable('trade_teams')) {
            $columns = array_values(array_filter(
                ['review_status', 'reviewed_at'],
                fn (string $column) => Schema::hasColumn('trade_teams', $column)
            ));
            if ($columns !== []) {
                Schema::table('trade_teams', fn (Blueprint $table) => $table->dropColumn($columns));
            }
        }
    }
};
