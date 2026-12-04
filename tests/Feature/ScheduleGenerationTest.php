<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\GameController;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ScheduleGenerationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('seasons', function (Blueprint $table) {
            $table->id();
            $table->boolean('is_current')->default(false);
            $table->string('season_year');
            $table->unsignedBigInteger('conference_id')->nullable();
            $table->timestamps();
        });
        Schema::create('conference', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->timestamps();
        });
        Schema::create('venues', function (Blueprint $table) {
            $table->id();
            $table->string('homecourt')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->timestamps();
        });
        Schema::create('teams', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->unsignedBigInteger('venue_id')->nullable();
            $table->timestamps();
        });
        Schema::create('games', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('season_id');
            $table->unsignedBigInteger('home_team_id');
            $table->unsignedBigInteger('away_team_id');
            $table->unsignedBigInteger('venue_id')->nullable();
            $table->dateTime('game_date');
            $table->unsignedSmallInteger('home_score')->nullable();
            $table->unsignedSmallInteger('away_score')->nullable();
            $table->string('status')->default('scheduled');
            $table->timestamps();
        });

        $conferenceId = DB::table('conference')->insertGetId(['name' => 'Test Cup']);
        DB::table('seasons')->insert([
            'is_current' => true,
            'season_year' => Carbon::now()->year.'-'.(Carbon::now()->year + 1),
            'conference_id' => $conferenceId,
        ]);
        for ($teamNumber = 1; $teamNumber <= 6; $teamNumber++) {
            DB::table('teams')->insert(['name' => 'Team '.$teamNumber]);
        }
    }

    protected function tearDown(): void
    {
        foreach (['games', 'teams', 'venues', 'seasons', 'conference'] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_preview_does_not_schedule_a_team_twice_on_the_same_day(): void
    {
        $date = Carbon::tomorrow();
        $endDate = $date->copy()->addDays(14);
        $request = Request::create('/api/games/preview', 'POST', [
            'start_date' => $date->toDateString(),
            'end_date' => $endDate->toDateString(),
            'days' => array_map(fn ($weekday) => [
                'weekday' => $weekday,
                'games_per_day' => 2,
                'times' => ['19:00', '21:30'],
            ], range(0, 6)),
        ]);

        $response = (new GameController())->previewSchedule($request)->getData(true);
        $games = $response['games'];
        $this->assertSame(30, $response['expected_games']);
        $this->assertCount(30, $games);

        $homeCounts = array_fill(1, 6, 0);
        $awayCounts = $homeCounts;
        $matchups = [];
        foreach (collect($games)->groupBy(fn ($game) => substr($game['game_date'], 0, 10)) as $dayGames) {
            $teamIds = [];
            $this->assertCount(2, $dayGames);
            foreach ($dayGames as $game) {
                $this->assertNotSame($game['home_team_id'], $game['away_team_id']);
                $teamIds[] = $game['home_team_id'];
                $teamIds[] = $game['away_team_id'];
                $homeCounts[$game['home_team_id']]++;
                $awayCounts[$game['away_team_id']]++;
                $key = $game['home_team_id'].':'.$game['away_team_id'];
                $matchups[$key] = ($matchups[$key] ?? 0) + 1;
            }
            $this->assertCount(4, array_unique($teamIds));
        }

        $this->assertCount(30, $matchups);
        $this->assertSame(array_fill(1, 6, 5), $homeCounts);
        $this->assertSame(array_fill(1, 6, 5), $awayCounts);
        $this->assertDatabaseCount('games', 0);
    }

    public function test_24_teams_each_play_46_games_with_balanced_home_and_away_games(): void
    {
        for ($teamNumber = 7; $teamNumber <= 24; $teamNumber++) {
            DB::table('teams')->insert(['name' => 'Team '.$teamNumber]);
        }

        $startDate = Carbon::tomorrow();
        $request = Request::create('/api/games/preview', 'POST', [
            'start_date' => $startDate->toDateString(),
            'end_date' => $startDate->copy()->addDays(45)->toDateString(),
            'days' => array_map(fn ($weekday) => [
                'weekday' => $weekday,
                'games_per_day' => 12,
                'times' => ['19:00'],
            ], range(0, 6)),
        ]);

        $response = (new GameController())->previewSchedule($request)->getData(true);
        $this->assertSame(552, $response['expected_games']);
        $this->assertSame(46, $response['games_per_team']);
        $this->assertCount(552, $response['games']);

        $gamesByTeam = array_fill(1, 24, 0);
        $homeGamesByTeam = array_fill(1, 24, 0);
        $awayGamesByTeam = array_fill(1, 24, 0);
        $directedMatchups = [];
        foreach ($response['games'] as $game) {
            $gamesByTeam[$game['home_team_id']]++;
            $gamesByTeam[$game['away_team_id']]++;
            $homeGamesByTeam[$game['home_team_id']]++;
            $awayGamesByTeam[$game['away_team_id']]++;
            $key = $game['home_team_id'].':'.$game['away_team_id'];
            $directedMatchups[$key] = ($directedMatchups[$key] ?? 0) + 1;
        }

        $this->assertSame(array_fill(1, 24, 46), $gamesByTeam);
        $this->assertSame(array_fill(1, 24, 23), $homeGamesByTeam);
        $this->assertSame(array_fill(1, 24, 23), $awayGamesByTeam);
        $this->assertCount(552, $directedMatchups);
        $this->assertSame([1], array_values(array_unique($directedMatchups)));
    }

    public function test_preview_rejects_daily_settings_that_do_not_cover_double_round_robin(): void
    {
        $date = Carbon::tomorrow();
        $request = Request::create('/api/games/preview', 'POST', [
            'start_date' => $date->toDateString(),
            'end_date' => $date->toDateString(),
            'days' => [[
                'weekday' => $date->dayOfWeek,
                'games_per_day' => 3,
                'times' => ['19:00'],
            ]],
        ]);

        try {
            (new GameController())->previewSchedule($request);
            $this->fail('A complete double round-robin must be scheduled.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(422, $exception->getStatusCode());
        }
    }

    public function test_preview_rejects_dates_outside_the_current_conference_range(): void
    {
        $startDate = Carbon::tomorrow()->addDays(2);
        DB::table('conference')->where('id', 1)->update([
            'start_date' => $startDate->toDateString(),
            'end_date' => $startDate->copy()->addDays(30)->toDateString(),
        ]);
        $request = Request::create('/api/games/preview', 'POST', [
            'start_date' => Carbon::tomorrow()->toDateString(),
            'end_date' => $startDate->copy()->addDays(10)->toDateString(),
            'days' => array_map(fn ($weekday) => [
                'weekday' => $weekday,
                'games_per_day' => 3,
                'times' => ['19:00'],
            ], range(0, 6)),
        ]);

        try {
            (new GameController())->previewSchedule($request);
            $this->fail('Schedule dates must stay inside the conference range.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(422, $exception->getStatusCode());
        }
    }

    public function test_preview_skips_optional_no_game_dates(): void
    {
        $startDate = Carbon::tomorrow();
        $noGameDate = $startDate->copy()->addDays(3);
        $request = Request::create('/api/games/preview', 'POST', [
            'start_date' => $startDate->toDateString(),
            'end_date' => $startDate->copy()->addDays(15)->toDateString(),
            'no_game_dates' => [$noGameDate->toDateString()],
            'days' => array_map(fn ($weekday) => [
                'weekday' => $weekday,
                'games_per_day' => 2,
                'times' => ['19:00', '21:30'],
            ], range(0, 6)),
        ]);

        $games = (new GameController())->previewSchedule($request)->getData(true)['games'];

        $this->assertCount(30, $games);
        $this->assertNotContains(
            $noGameDate->toDateString(),
            array_map(fn ($game) => substr($game['game_date'], 0, 10), $games)
        );
    }

    public function test_preview_generates_a_double_round_robin_for_odd_team_count(): void
    {
        DB::table('teams')->where('id', 6)->delete();
        $date = Carbon::tomorrow();
        $request = Request::create('/api/games/preview', 'POST', [
            'start_date' => $date->toDateString(),
            'end_date' => $date->copy()->addDays(9)->toDateString(),
            'days' => array_map(fn ($weekday) => [
                'weekday' => $weekday,
                'games_per_day' => 2,
                'times' => ['19:00', '21:30'],
            ], range(0, 6)),
        ]);

        $games = (new GameController())->previewSchedule($request)->getData(true)['games'];
        $this->assertCount(20, $games);
        $directedMatchups = [];
        foreach (collect($games)->groupBy(fn ($game) => substr($game['game_date'], 0, 10)) as $dayGames) {
            $teamIds = [];
            $this->assertCount(2, $dayGames);
            foreach ($dayGames as $game) {
                $teamIds[] = $game['home_team_id'];
                $teamIds[] = $game['away_team_id'];
                $key = $game['home_team_id'].':'.$game['away_team_id'];
                $this->assertArrayNotHasKey($key, $directedMatchups);
                $directedMatchups[$key] = true;
            }
            $this->assertCount(4, array_unique($teamIds));
        }

        $this->assertCount(20, $directedMatchups);
    }

    public function test_preview_handles_mixed_daily_game_counts(): void
    {
        $startDate = Carbon::now()->next(Carbon::MONDAY);
        $request = Request::create('/api/games/preview', 'POST', [
            'start_date' => $startDate->toDateString(),
            'end_date' => $startDate->copy()->addDays(13)->toDateString(),
            'days' => [
                ['weekday' => 1, 'games_per_day' => 3, 'times' => ['19:00', '21:30']],
                ['weekday' => 2, 'games_per_day' => 3, 'times' => ['19:00', '21:30']],
                ['weekday' => 3, 'games_per_day' => 3, 'times' => ['19:00', '21:30']],
                ['weekday' => 4, 'games_per_day' => 2, 'times' => ['19:00', '21:30']],
                ['weekday' => 5, 'games_per_day' => 2, 'times' => ['19:00', '21:30']],
                ['weekday' => 6, 'games_per_day' => 2, 'times' => ['19:00', '21:30']],
            ],
        ]);

        $games = (new GameController())->previewSchedule($request)->getData(true)['games'];
        $this->assertCount(30, $games);
        foreach (collect($games)->groupBy(fn ($game) => substr($game['game_date'], 0, 10)) as $date => $dayGames) {
            $weekday = Carbon::parse($date)->dayOfWeek;
            $this->assertCount($weekday <= 3 ? 3 : 2, $dayGames);
            $teamIds = [];
            foreach ($dayGames as $game) {
                $teamIds[] = $game['home_team_id'];
                $teamIds[] = $game['away_team_id'];
            }
            $this->assertCount(count($teamIds), array_unique($teamIds));
        }
    }

    public function test_admin_can_edit_and_delete_a_scheduled_game(): void
    {
        $venueId = DB::table('venues')->insertGetId(['homecourt' => 'Team 2 Arena']);
        DB::table('teams')->where('id', 2)->update(['venue_id' => $venueId]);
        $gameId = DB::table('games')->insertGetId([
            'season_id' => 1,
            'home_team_id' => 1,
            'away_team_id' => 2,
            'game_date' => Carbon::tomorrow()->setTime(19, 0)->toDateTimeString(),
            'status' => 'scheduled',
        ]);
        $request = Request::create('/api/games/'.$gameId, 'PUT', [
            'home_team_id' => 2,
            'away_team_id' => 1,
            'game_date' => Carbon::tomorrow()->addDay()->setTime(20, 0)->toDateTimeString(),
        ]);

        $updated = (new GameController())->update($request, $gameId)->getData(true)['game'];

        $this->assertSame($venueId, $updated['venue']['id']);
        $this->assertDatabaseHas('games', [
            'id' => $gameId,
            'home_team_id' => 2,
            'away_team_id' => 1,
        ]);

        (new GameController())->destroy($gameId);
        $this->assertDatabaseMissing('games', ['id' => $gameId]);
    }

    public function test_confirmation_rejects_duplicate_team_game_dates(): void
    {
        $date = Carbon::tomorrow()->setTime(19, 0)->toDateTimeString();
        $request = Request::create('/api/games/confirm', 'POST', [
            'season_id' => 1,
            'games' => [
                ['home_team_id' => 1, 'away_team_id' => 2, 'game_date' => $date],
                ['home_team_id' => 1, 'away_team_id' => 3, 'game_date' => $date],
            ],
        ]);

        try {
            (new GameController())->confirmSchedule($request);
            $this->fail('A team cannot play twice on one day.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(422, $exception->getStatusCode());
        }

        $this->assertDatabaseCount('games', 0);
    }
}
