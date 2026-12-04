<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('conference')) {
            return;
        }

        $addStartDate = ! Schema::hasColumn('conference', 'start_date');
        $addEndDate = ! Schema::hasColumn('conference', 'end_date');
        if (! $addStartDate && ! $addEndDate) {
            return;
        }

        Schema::table('conference', function (Blueprint $table) use ($addStartDate, $addEndDate) {
            if ($addStartDate) {
                $table->date('start_date')->nullable();
            }
            if ($addEndDate) {
                $table->date('end_date')->nullable();
            }
        });
    }

    public function down(): void
    {
        // Keep conference dates: this migration may run after they were added directly in Supabase.
    }
};
