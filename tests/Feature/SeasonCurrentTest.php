<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\SeasonController;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SeasonCurrentTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('seasons', function (Blueprint $table) {
            $table->id();
            $table->string('season_year');
            $table->string('conference_season')->nullable();
            $table->unsignedBigInteger('conference_id')->nullable();
            $table->boolean('is_current')->default(false);
            $table->timestamps();
        });
        Schema::create('conference', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('seasons');
        Schema::dropIfExists('conference');

        parent::tearDown();
    }

    public function test_checking_a_season_makes_it_the_only_current_season(): void
    {
        $firstSeasonId = DB::table('seasons')->insertGetId([
            'season_year' => '2024-2025',
            'is_current' => true,
        ]);
        $secondSeasonId = DB::table('seasons')->insertGetId([
            'season_year' => '2025-2026',
            'is_current' => false,
        ]);

        $request = Request::create('/api/seasons/'.$secondSeasonId.'/current', 'PUT', ['is_current' => true]);
        (new SeasonController())->setCurrent($request, $secondSeasonId);

        $this->assertDatabaseHas('seasons', ['id' => $firstSeasonId, 'is_current' => false]);
        $this->assertDatabaseHas('seasons', ['id' => $secondSeasonId, 'is_current' => true]);
    }

    public function test_unchecking_current_season_clears_the_current_selection(): void
    {
        $seasonId = DB::table('seasons')->insertGetId([
            'season_year' => '2025-2026',
            'is_current' => true,
        ]);

        $request = Request::create('/api/seasons/'.$seasonId.'/current', 'PUT', ['is_current' => false]);
        (new SeasonController())->setCurrent($request, $seasonId);

        $this->assertDatabaseHas('seasons', ['id' => $seasonId, 'is_current' => false]);
    }

    public function test_editing_a_season_updates_its_conference_dates(): void
    {
        $conferenceId = DB::table('conference')->insertGetId(['name' => 'All-Filipino Cup']);
        $seasonId = DB::table('seasons')->insertGetId([
            'season_year' => '2025-2026',
            'conference_season' => 'All-Filipino Cup 2025-2026',
            'conference_id' => $conferenceId,
            'is_current' => false,
        ]);
        $request = Request::create('/api/seasons/'.$seasonId, 'PUT', [
            'season_year' => '2026-2027',
            'conference_season' => 'All-Filipino Cup 2026-2027',
            'conference_id' => $conferenceId,
            'start_date' => '2026-10-01',
            'end_date' => '2027-01-15',
        ]);

        $response = (new SeasonController())->update($request, $seasonId)->getData(true);

        $this->assertSame('2026-2027', $response['season']['season_year']);
        $this->assertSame('2026-10-01', $response['season']['conference']['start_date']);
        $this->assertSame('2027-01-15', $response['season']['conference']['end_date']);
        $this->assertDatabaseHas('conference', [
            'id' => $conferenceId,
            'start_date' => '2026-10-01',
            'end_date' => '2027-01-15',
        ]);
    }

    public function test_adding_a_season_saves_dates_on_its_conference(): void
    {
        $conferenceId = DB::table('conference')->insertGetId(['name' => 'Commissioner Cup']);
        $request = Request::create('/api/seasons', 'POST', [
            'season_year' => '2026-2027',
            'conference_season' => 'Commissioner Cup 2026-2027',
            'conference_id' => $conferenceId,
            'is_current' => false,
            'start_date' => '2026-11-01',
            'end_date' => '2027-02-01',
        ]);

        $response = (new SeasonController())->store($request)->getData(true);

        $this->assertSame('2026-2027', $response['season_year']);
        $this->assertDatabaseHas('conference', [
            'id' => $conferenceId,
            'start_date' => '2026-11-01',
            'end_date' => '2027-02-01',
        ]);
    }

    public function test_season_list_includes_conference_dates_for_calendars(): void
    {
        $conferenceId = DB::table('conference')->insertGetId([
            'name' => 'All-Filipino Cup',
            'start_date' => '2026-10-01',
            'end_date' => '2027-01-15',
        ]);
        DB::table('seasons')->insert([
            'season_year' => '2026-2027',
            'conference_season' => 'All-Filipino Cup 2026-2027',
            'conference_id' => $conferenceId,
            'is_current' => true,
        ]);

        $seasons = (new SeasonController())->seasons()->getData(true);

        $this->assertSame('2026-10-01', $seasons[0]['conference']['start_date']);
        $this->assertSame('2027-01-15', $seasons[0]['conference']['end_date']);
    }
}