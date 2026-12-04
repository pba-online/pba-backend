<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\AwardController;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AwardsManagementTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('seasons', function (Blueprint $table) {
            $table->id();
            $table->string('season_year');
            $table->boolean('is_current')->default(false);
            $table->timestamps();
        });
        Schema::create('teams', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });
        Schema::create('players', function (Blueprint $table) {
            $table->id();
            $table->string('first_name');
            $table->string('last_name');
            $table->timestamps();
        });
        Schema::create('coaches', function (Blueprint $table) {
            $table->id();
            $table->string('first_name');
            $table->string('last_name');
            $table->timestamps();
        });
        Schema::create('team_rosters', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('team_id');
            $table->unsignedBigInteger('player_id');
            $table->unsignedBigInteger('season_id');
            $table->timestamps();
        });
        Schema::create('team_coaches', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('team_id');
            $table->unsignedBigInteger('coach_id');
            $table->unsignedBigInteger('season_id');
            $table->timestamps();
        });
        Schema::create('awards', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('season_id');
            $table->string('name');
            $table->unsignedBigInteger('player_id')->nullable();
            $table->unsignedBigInteger('coach_id')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        foreach (['awards', 'team_coaches', 'team_rosters', 'coaches', 'players', 'teams', 'seasons'] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_admin_awards_are_saved_for_rostered_players_and_coaches(): void
    {
        [$seasonId, $teamId, $playerIds, $coachId] = $this->createSeasonRecipients();
        $controller = new AwardController();
        $response = $controller->save(Request::create('/api/awards', 'PUT', [
            'season_id' => $seasonId,
            'winners' => $this->winners($playerIds, $coachId),
        ]));

        $this->assertSame('Season awards saved', $response->getData(true)['message']);
        $this->assertDatabaseCount('awards', 21);
        $this->assertDatabaseHas('awards', [
            'season_id' => $seasonId,
            'name' => 'Season MVP',
            'player_id' => $playerIds[0],
            'team_id' => $teamId,
        ]);
        $this->assertSame(5, DB::table('awards')->where('name', 'All-PBA 1st Team')->count());
        $this->assertDatabaseHas('awards', [
            'season_id' => $seasonId,
            'name' => 'Coach of the Year',
            'coach_id' => $coachId,
            'team_id' => $teamId,
        ]);
    }

    public function test_a_player_cannot_appear_on_multiple_all_pba_teams(): void
    {
        [$seasonId, , $playerIds, $coachId] = $this->createSeasonRecipients();
        $winners = $this->winners($playerIds, $coachId);
        $winners['all_pba']['second'][0] = $playerIds[0];

        try {
            (new AwardController())->save(Request::create('/api/awards', 'PUT', [
                'season_id' => $seasonId,
                'winners' => $winners,
            ]));
            $this->fail('A player must not be assigned to multiple All-PBA teams.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('winners.all_pba', $exception->errors());
        }

        $this->assertDatabaseCount('awards', 0);
    }

    public function test_saving_awards_again_replaces_the_seasons_previous_selections(): void
    {
        [$seasonId, , $playerIds, $coachId] = $this->createSeasonRecipients();
        $winners = $this->winners($playerIds, $coachId);
        $this->saveAwards($seasonId, $winners);

        $winners['season_mvp'] = $playerIds[5];
        $this->saveAwards($seasonId, $winners);

        $this->assertDatabaseCount('awards', 21);
        $this->assertDatabaseHas('awards', [
            'season_id' => $seasonId,
            'name' => 'Season MVP',
            'player_id' => $playerIds[5],
        ]);
        $this->assertDatabaseMissing('awards', [
            'season_id' => $seasonId,
            'name' => 'Season MVP',
            'player_id' => $playerIds[0],
        ]);
    }

    private function createSeasonRecipients(): array
    {
        $seasonId = DB::table('seasons')->insertGetId(['season_year' => '2026-2027']);
        $teamId = DB::table('teams')->insertGetId(['name' => 'Test Team']);
        $playerIds = [];

        for ($number = 1; $number <= 15; $number++) {
            $playerId = DB::table('players')->insertGetId([
                'first_name' => 'Player',
                'last_name' => (string) $number,
            ]);
            $playerIds[] = $playerId;
            DB::table('team_rosters')->insert([
                'team_id' => $teamId,
                'player_id' => $playerId,
                'season_id' => $seasonId,
            ]);
        }

        $coachId = DB::table('coaches')->insertGetId([
            'first_name' => 'Coach',
            'last_name' => 'One',
        ]);
        DB::table('team_coaches')->insert([
            'team_id' => $teamId,
            'coach_id' => $coachId,
            'season_id' => $seasonId,
        ]);

        return [$seasonId, $teamId, $playerIds, $coachId];
    }

    private function winners(array $playerIds, int $coachId): array
    {
        return [
            'season_mvp' => $playerIds[0],
            'rookie_of_the_year' => $playerIds[1],
            'defensive_player_of_the_year' => $playerIds[2],
            'coach_of_the_year' => $coachId,
            'sixth_man_of_the_year' => $playerIds[3],
            'most_improved_player' => $playerIds[4],
            'all_pba' => [
                'first' => array_slice($playerIds, 0, 5),
                'second' => array_slice($playerIds, 5, 5),
                'third' => array_slice($playerIds, 10, 5),
            ],
        ];
    }

    private function saveAwards(int $seasonId, array $winners): void
    {
        (new AwardController())->save(Request::create('/api/awards', 'PUT', [
            'season_id' => $seasonId,
            'winners' => $winners,
        ]));
    }
}
