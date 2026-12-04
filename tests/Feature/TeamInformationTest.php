<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\TeamController;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TeamInformationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('divisions', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });
        Schema::create('venues', function (Blueprint $table) {
            $table->id();
            $table->string('homecourt')->nullable();
            $table->string('city')->nullable();
            $table->unsignedInteger('capacity')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->timestamps();
        });
        Schema::create('teams', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('abbreviation')->nullable();
            $table->string('city')->nullable();
            $table->unsignedBigInteger('division_id')->nullable();
            $table->unsignedBigInteger('venue_id')->nullable();
            $table->timestamps();
        });
        Schema::create('team_owners', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('team_id');
            $table->string('owner_name');
            $table->string('company')->nullable();
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        foreach (['team_owners', 'teams', 'venues', 'divisions'] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_admin_team_edit_updates_team_owner_and_venue_together(): void
    {
        $divisionId = DB::table('divisions')->insertGetId(['name' => 'North']);
        $teamId = DB::table('teams')->insertGetId(['name' => 'Old Team']);
        $request = Request::create('/api/teams/'.$teamId, 'PUT', [
            'name' => 'New Team',
            'abbreviation' => 'NEW',
            'city' => 'Manila',
            'division_id' => $divisionId,
            'owner_name' => 'Alex Owner',
            'company' => 'PBA Group',
            'arena' => 'City Arena',
            'capacity' => 18000,
        ]);

        $response = (new TeamController())->update($request, $teamId);
        $team = $response->getData(true)['team'];

        $this->assertSame('New Team', $team['name']);
        $this->assertSame('City Arena', $team['arena']);
        $this->assertDatabaseHas('teams', [
            'id' => $teamId,
            'name' => 'New Team',
            'city' => 'Manila',
            'division_id' => $divisionId,
        ]);
        $this->assertDatabaseHas('team_owners', [
            'team_id' => $teamId,
            'owner_name' => 'Alex Owner',
            'company' => 'PBA Group',
        ]);
        $this->assertDatabaseHas('venues', [
            'homecourt' => 'City Arena',
            'city' => 'Manila',
            'capacity' => 18000,
            'team_id' => $teamId,
        ]);
    }
}
