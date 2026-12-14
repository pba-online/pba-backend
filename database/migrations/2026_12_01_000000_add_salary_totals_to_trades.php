<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('trades')) {
            Schema::table('trades', function (Blueprint $table) {
                if (! Schema::hasColumn('trades', 'side_a_total')) {
                    $table->bigInteger('side_a_total')->nullable();
                }
                if (! Schema::hasColumn('trades', 'side_b_total')) {
                    $table->bigInteger('side_b_total')->nullable();
                }
                if (! Schema::hasColumn('trades', 'salary_difference')) {
                    $table->bigInteger('salary_difference')->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('trades')) {
            $columns = array_values(array_filter(
                ['side_a_total', 'side_b_total', 'salary_difference'],
                fn (string $column) => Schema::hasColumn('trades', $column)
            ));
            if ($columns !== []) {
                Schema::table('trades', fn (Blueprint $table) => $table->dropColumn($columns));
            }
        }
    }
};
