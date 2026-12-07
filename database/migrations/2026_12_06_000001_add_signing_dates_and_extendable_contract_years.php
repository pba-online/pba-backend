<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('contracts') && ! Schema::hasColumn('contracts', 'signed_date')) {
            Schema::table('contracts', function (Blueprint $table) {
                $table->date('signed_date')->nullable();
            });
        }

        if (Schema::hasTable('contract_years') && Schema::hasColumn('contract_years', 'season_id')) {
            Schema::table('contract_years', function (Blueprint $table) {
                $table->foreignId('season_id')->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('contract_years') && Schema::hasColumn('contract_years', 'season_id')) {
            if (DB::table('contract_years')->whereNull('season_id')->exists()) {
                throw new RuntimeException('Cannot make contract_years.season_id required while unscheduled contract years exist.');
            }

            Schema::table('contract_years', function (Blueprint $table) {
                $table->foreignId('season_id')->nullable(false)->change();
            });
        }

        if (Schema::hasTable('contracts') && Schema::hasColumn('contracts', 'signed_date')) {
            Schema::table('contracts', function (Blueprint $table) {
                $table->dropColumn('signed_date');
            });
        }
    }
};
