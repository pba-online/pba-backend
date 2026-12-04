<?php

namespace Tests\Feature;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class NotificationsSchemaMigrationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('teams', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->unsignedBigInteger('venue_id')->nullable();
        });
        Schema::create('venues', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('city')->nullable();
            $table->unsignedInteger('capacity')->nullable();
            $table->string('address')->nullable();
            $table->timestamps();
        });
        Schema::create('team_owners', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('team_id');
            $table->string('name');
            $table->string('company')->nullable();
            $table->timestamps();
        });
        Schema::create('players', function (Blueprint $table) {
            $table->id();
        });
        Schema::create('trades', function (Blueprint $table) {
            $table->id();
        });
        Schema::create('games', function (Blueprint $table) {
            $table->id();
        });
        Schema::create('profiles', function (Blueprint $table) {
            $table->uuid('id')->primary();
        });
        Schema::create('notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('user_id')->constrained('profiles', 'id');
            $table->string('type', 50);
            $table->string('title');
            $table->text('message')->nullable();
            $table->foreignId('game_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('is_read')->default(false);
            $table->timestampTz('read_at')->nullable();
            $table->timestampTz('created_at')->useCurrent();
        });
    }

    protected function tearDown(): void
    {
        foreach (['notifications', 'profiles', 'trades', 'games', 'players', 'team_owners', 'venues', 'teams'] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_existing_supabase_notifications_table_can_store_team_trade_notifications(): void
    {
        $migration = require base_path('database/migrations/2026_12_04_000000_add_team_trade_notifications_and_player_types.php');
        $migration->up();

        $teamId = DB::table('teams')->insertGetId(['name' => 'Team One']);
        $tradeId = DB::table('trades')->insertGetId([]);
        DB::table('notifications')->insert([
            'user_id' => null,
            'team_id' => $teamId,
            'trade_id' => $tradeId,
            'type' => 'proposal',
            'title' => 'Trade proposal',
            'message' => 'A team proposed a trade.',
            'is_read' => false,
            'created_at' => now(),
        ]);

        $this->assertDatabaseHas('notifications', [
            'team_id' => $teamId,
            'trade_id' => $tradeId,
            'user_id' => null,
            'is_read' => false,
        ]);
    }
}
