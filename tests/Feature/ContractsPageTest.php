<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\ContractController;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ContractsPageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('teams', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });
        Schema::create('players', function (Blueprint $table) {
            $table->id();
            $table->string('first_name');
            $table->string('last_name');
        });
        Schema::create('coaches', function (Blueprint $table) {
            $table->id();
            $table->string('name');
        });
        Schema::create('seasons', function (Blueprint $table) {
            $table->id();
            $table->string('season_year');
        });
        Schema::create('contracts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('team_id')->nullable();
            $table->foreignId('player_id')->nullable();
            $table->foreignId('coach_id')->nullable();
            $table->foreignId('start_season_id')->nullable();
            $table->foreignId('end_season_id')->nullable();
            $table->decimal('total_salary', 12, 2)->default(0);
            $table->string('contract_type');
            $table->string('status');
        });
        Schema::create('contract_years', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_id');
            $table->decimal('salary', 12, 2)->default(0);
            $table->boolean('player_option')->default(false);
            $table->boolean('team_option')->default(false);
            for ($year = 1; $year <= 5; $year++) {
                $table->decimal('year_'.$year, 12, 2)->nullable();
            }
        });
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('contract_years');
        Schema::dropIfExists('contracts');
        Schema::dropIfExists('seasons');
        Schema::dropIfExists('coaches');
        Schema::dropIfExists('players');
        Schema::dropIfExists('teams');

        parent::tearDown();
    }

    public function test_contracts_use_live_schema_columns_and_yearly_salary_fields(): void
    {
        $teamId = DB::table('teams')->insertGetId(['name' => 'Harbor Hawks']);
        $playerId = DB::table('players')->insertGetId(['first_name' => 'Jamie', 'last_name' => 'Reed']);
        $seasonId = DB::table('seasons')->insertGetId(['season_year' => '2025-2026']);
        $contractId = DB::table('contracts')->insertGetId([
            'team_id' => $teamId,
            'player_id' => $playerId,
            'start_season_id' => $seasonId,
            'end_season_id' => $seasonId,
            'total_salary' => 1800000,
            'contract_type' => 'standard',
            'status' => 'active',
        ]);
        DB::table('contract_years')->insert([
            'contract_id' => $contractId,
            'salary' => 1000000,
            'year_1' => 1000000,
            'year_2' => 800000,
            'player_option' => false,
            'team_option' => true,
        ]);

        $response = (new ContractController)->index(Request::create('/api/contracts', 'GET', ['type' => 'player']));
        $contract = $response->getData(true)[0];

        $this->assertSame('Jamie Reed', $contract['name']);
        $this->assertSame('Harbor Hawks', $contract['team']['name']);
        $this->assertSame(2, $contract['years_count']);
        $this->assertSame('2025-2026', $contract['years'][0]['year']);
        $this->assertSame('2026-2027', $contract['years'][1]['year']);
        $this->assertEquals(800000, $contract['years'][1]['salary']);
        $this->assertEquals(1800000, $contract['total_salary']);
    }

    public function test_contract_listing_does_not_select_unjoined_person_tables(): void
    {
        Schema::table('contracts', function (Blueprint $table) {
            $table->dropColumn('coach_id');
        });

        $teamId = DB::table('teams')->insertGetId(['name' => 'Harbor Hawks']);
        $playerId = DB::table('players')->insertGetId(['first_name' => 'Jamie', 'last_name' => 'Reed']);
        DB::table('contracts')->insert([
            'team_id' => $teamId,
            'player_id' => $playerId,
            'total_salary' => 1000000,
            'contract_type' => 'standard',
            'status' => 'active',
        ]);

        $response = (new ContractController)->index(Request::create('/api/contracts', 'GET', ['type' => 'player']));

        $this->assertSame('Jamie Reed', $response->getData(true)[0]['name']);
    }

    public function test_coach_contracts_are_listed_and_admin_can_edit_salaries(): void
    {
        $teamId = DB::table('teams')->insertGetId(['name' => 'Harbor Hawks']);
        $coachId = DB::table('coaches')->insertGetId(['name' => 'Casey Coach']);
        $contractId = DB::table('contracts')->insertGetId([
            'team_id' => $teamId,
            'coach_id' => $coachId,
            'total_salary' => 1500000,
            'contract_type' => 'coach',
            'status' => 'active',
        ]);
        DB::table('contract_years')->insert([
            'contract_id' => $contractId,
            'salary' => 1000000,
            'year_1' => 1000000,
            'year_2' => 500000,
            'player_option' => false,
            'team_option' => false,
        ]);

        $listed = (new ContractController)->index(Request::create('/api/contracts', 'GET', ['type' => 'coach']));
        $this->assertSame('Casey Coach', $listed->getData(true)[0]['name']);
        $this->assertSame('coach', $listed->getData(true)[0]['type']);

        $request = Request::create('/api/contracts/'.$contractId, 'PUT', [
            'years' => [
                ['year_number' => 1, 'salary' => 1200000],
                ['year_number' => 2, 'salary' => 600000],
            ],
        ]);
        $admin = new User;
        $admin->setAttribute('role', 'admin');
        $request->setUserResolver(fn () => $admin);

        $response = (new ContractController)->update($request, $contractId);

        $this->assertEquals(1800000, $response->getData(true)['contract']['total_salary']);
        $this->assertEquals(1200000, DB::table('contract_years')->value('year_1'));
        $this->assertEquals(600000, DB::table('contract_years')->value('year_2'));
        $this->assertEquals(1800000, DB::table('contracts')->value('total_salary'));
    }

    public function test_team_users_cannot_edit_another_teams_contract(): void
    {
        $teamId = DB::table('teams')->insertGetId(['name' => 'Harbor Hawks']);
        $otherTeamId = DB::table('teams')->insertGetId(['name' => 'Cebu Titans']);
        $playerId = DB::table('players')->insertGetId(['first_name' => 'Jamie', 'last_name' => 'Reed']);
        $contractId = DB::table('contracts')->insertGetId([
            'team_id' => $teamId,
            'player_id' => $playerId,
            'total_salary' => 1000000,
            'contract_type' => 'standard',
            'status' => 'active',
        ]);
        DB::table('contract_years')->insert([
            'contract_id' => $contractId,
            'salary' => 1000000,
            'year_1' => 1000000,
            'player_option' => false,
            'team_option' => false,
        ]);

        $request = Request::create('/api/contracts/'.$contractId, 'PUT', [
            'years' => [['year_number' => 1, 'salary' => 900000]],
        ]);
        $teamUser = new User;
        $teamUser->setAttribute('role', 'team');
        $teamUser->setAttribute('team_id', $otherTeamId);
        $request->setUserResolver(fn () => $teamUser);

        try {
            (new ContractController)->update($request, $contractId);
            $this->fail('A team user must not edit another team contract.');
        } catch (HttpException $exception) {
            $this->assertSame(404, $exception->getStatusCode());
        }

        $this->assertEquals(1000000, DB::table('contracts')->value('total_salary'));
    }

    public function test_team_users_can_edit_their_own_player_contract(): void
    {
        $teamId = DB::table('teams')->insertGetId(['name' => 'Harbor Hawks']);
        $playerId = DB::table('players')->insertGetId(['first_name' => 'Jamie', 'last_name' => 'Reed']);
        $contractId = DB::table('contracts')->insertGetId([
            'team_id' => $teamId,
            'player_id' => $playerId,
            'total_salary' => 1000000,
            'contract_type' => 'standard',
            'status' => 'active',
        ]);
        DB::table('contract_years')->insert([
            'contract_id' => $contractId,
            'salary' => 1000000,
            'year_1' => 1000000,
            'player_option' => false,
            'team_option' => false,
        ]);

        $request = Request::create('/api/contracts/'.$contractId, 'PUT', [
            'years' => [['year_number' => 1, 'salary' => 1200000]],
        ]);
        $teamUser = new User;
        $teamUser->setAttribute('role', 'team');
        $teamUser->setAttribute('team_id', $teamId);
        $request->setUserResolver(fn () => $teamUser);

        $response = (new ContractController)->update($request, $contractId);

        $this->assertEquals(1200000, $response->getData(true)['contract']['total_salary']);
        $this->assertEquals(1200000, DB::table('contract_years')->value('year_1'));
        $this->assertEquals(1200000, DB::table('contracts')->value('total_salary'));
    }

    public function test_contracts_support_season_salary_rows(): void
    {
        Schema::table('contract_years', function (Blueprint $table) {
            $table->unsignedBigInteger('season_id')->nullable();
            $table->unsignedTinyInteger('year_number')->nullable();
        });

        $teamId = DB::table('teams')->insertGetId(['name' => 'Harbor Hawks']);
        $playerId = DB::table('players')->insertGetId(['first_name' => 'Jamie', 'last_name' => 'Reed']);
        $firstSeasonId = DB::table('seasons')->insertGetId(['season_year' => '2025-2026']);
        $secondSeasonId = DB::table('seasons')->insertGetId(['season_year' => '2026-2027']);
        $contractId = DB::table('contracts')->insertGetId([
            'team_id' => $teamId,
            'player_id' => $playerId,
            'start_season_id' => $firstSeasonId,
            'end_season_id' => $secondSeasonId,
            'total_salary' => 300000,
            'contract_type' => 'standard',
            'status' => 'active',
        ]);
        DB::table('contract_years')->insert([
            [
                'contract_id' => $contractId,
                'season_id' => $firstSeasonId,
                'year_number' => 1,
                'salary' => 100000,
            ],
            [
                'contract_id' => $contractId,
                'season_id' => $secondSeasonId,
                'year_number' => 2,
                'salary' => 200000,
            ],
        ]);

        $listed = (new ContractController)->index(Request::create('/api/contracts', 'GET', ['type' => 'player']));
        $contract = $listed->getData(true)[0];
        $this->assertSame('2025-2026', $contract['years'][0]['year']);
        $this->assertSame($secondSeasonId, $contract['years'][1]['season_id']);

        $request = Request::create('/api/contracts/'.$contractId, 'PUT', [
            'years' => [
                ['year_number' => 1, 'salary' => 150000],
                ['year_number' => 2, 'salary' => 250000],
            ],
        ]);
        $admin = new User;
        $admin->setAttribute('role', 'admin');
        $request->setUserResolver(fn () => $admin);

        (new ContractController)->update($request, $contractId);

        $this->assertEquals(150000, DB::table('contract_years')->where('year_number', 1)->value('salary'));
        $this->assertEquals(400000, DB::table('contracts')->value('total_salary'));
    }
}
