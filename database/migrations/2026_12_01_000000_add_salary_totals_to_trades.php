<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('trades', function (Blueprint $table) {
            $table->bigInteger('side_a_total')->nullable();
            $table->bigInteger('side_b_total')->nullable();
            $table->bigInteger('salary_difference')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('trades', function (Blueprint $table) {
            $table->dropColumn(['side_a_total', 'side_b_total', 'salary_difference']);
        });
    }
};
