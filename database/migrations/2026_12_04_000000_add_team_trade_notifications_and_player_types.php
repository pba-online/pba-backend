<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('team_owner') && ! Schema::hasTable('team_owners')) {
            Schema::rename('team_owner', 'team_owners');
        }

        if (Schema::hasTable('team_owners') && Schema::hasColumn('team_owners', 'name') && ! Schema::hasColumn('team_owners', 'owner_name')) {
            Schema::table('team_owners', function (Blueprint $table) {
                $table->renameColumn('name', 'owner_name');
            });
        }

        if (Schema::hasTable('venues') && Schema::hasColumn('venues', 'name') && ! Schema::hasColumn('venues', 'homecourt')) {
            Schema::table('venues', function (Blueprint $table) {
                $table->renameColumn('name', 'homecourt');
            });
        }

        if (Schema::hasTable('venues') && ! Schema::hasColumn('venues', 'team_id')) {
            Schema::table('venues', function (Blueprint $table) {
                $table->foreignId('team_id')->nullable()->constrained()->nullOnDelete();
            });
        }
        if (Schema::hasTable('teams') && Schema::hasTable('venues') && Schema::hasColumn('teams', 'venue_id')) {
            DB::table('teams')
                ->whereNotNull('venue_id')
                ->orderBy('id')
                ->get(['id', 'venue_id'])
                ->each(function ($team) {
                    DB::table('venues')
                        ->where('id', $team->venue_id)
                        ->whereNull('team_id')
                        ->update(['team_id' => $team->id]);
                });
        }

        if (Schema::hasTable('players') && ! Schema::hasColumn('players', 'player_types')) {
            Schema::table('players', function (Blueprint $table) {
                $table->jsonb('player_types')->nullable();
            });
        }

        if (Schema::hasTable('trades') && ! Schema::hasColumn('trades', 'admin_reason')) {
            Schema::table('trades', function (Blueprint $table) {
                $table->text('admin_reason')->nullable();
            });
        }

        if (! Schema::hasTable('notifications')) {
            Schema::create('notifications', function (Blueprint $table) {
                $table->id();
                $table->uuid('user_id')->nullable();
                $table->foreignId('team_id')->nullable()->constrained()->cascadeOnDelete();
                $table->string('type', 50);
                $table->string('title');
                $table->text('message')->nullable();
                $table->foreignId('game_id')->nullable()->constrained()->nullOnDelete();
                $table->foreignId('trade_id')->nullable()->constrained('trades')->nullOnDelete();
                $table->boolean('is_read')->default(false);
                $table->timestampTz('read_at')->nullable();
                $table->timestampTz('created_at')->useCurrent();
                $table->index(['team_id', 'is_read']);
            });
        } else {
            if (Schema::hasColumn('notifications', 'user_id')) {
                Schema::table('notifications', function (Blueprint $table) {
                    $table->uuid('user_id')->nullable()->change();
                });
            }
            if (! Schema::hasColumn('notifications', 'team_id')) {
                Schema::table('notifications', function (Blueprint $table) {
                    $table->foreignId('team_id')->nullable()->constrained()->cascadeOnDelete();
                });
            }
            if (! Schema::hasColumn('notifications', 'trade_id')) {
                Schema::table('notifications', function (Blueprint $table) {
                    $table->foreignId('trade_id')->nullable()->constrained('trades')->nullOnDelete();
                });
            }
        }
    }

    public function down(): void
    {
        Schema::table('trades', function (Blueprint $table) {
            $table->dropColumn('admin_reason');
        });

        Schema::table('players', function (Blueprint $table) {
            $table->dropColumn('player_types');
        });

        if (Schema::hasTable('notifications')) {
            if (Schema::hasColumn('notifications', 'trade_id')) {
                Schema::table('notifications', function (Blueprint $table) {
                    $table->dropConstrainedForeignId('trade_id');
                });
            }
            if (Schema::hasColumn('notifications', 'team_id')) {
                Schema::table('notifications', function (Blueprint $table) {
                    $table->dropConstrainedForeignId('team_id');
                });
            }
        }

        if (Schema::hasColumn('venues', 'team_id')) {
            Schema::table('venues', function (Blueprint $table) {
                $table->dropConstrainedForeignId('team_id');
            });
        }
        if (Schema::hasColumn('venues', 'homecourt') && ! Schema::hasColumn('venues', 'name')) {
            Schema::table('venues', function (Blueprint $table) {
                $table->renameColumn('homecourt', 'name');
            });
        }
        if (Schema::hasColumn('team_owners', 'owner_name') && ! Schema::hasColumn('team_owners', 'name')) {
            Schema::table('team_owners', function (Blueprint $table) {
                $table->renameColumn('owner_name', 'name');
            });
        }
    }
};
