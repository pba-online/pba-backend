<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\TradeController;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TradeApprovalTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('teams', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });
        Schema::create('seasons', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->boolean('is_current')->default(false);
            $table->timestamps();
        });
        Schema::create('players', function (Blueprint $table) {
            $table->id();
            $table->string('first_name');
            $table->string('last_name');
            $table->string('status')->nullable();
            $table->timestamps();
        });
        Schema::create('team_rosters', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('team_id');
            $table->unsignedBigInteger('player_id');
            $table->unsignedBigInteger('season_id');
            $table->timestamps();
        });
        Schema::create('contracts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('team_id');
            $table->unsignedBigInteger('player_id')->nullable();
            $table->string('type')->default('player');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        Schema::create('contract_years', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('contract_id');
            $table->unsignedBigInteger('season_id');
            $table->bigInteger('salary');
            $table->unsignedTinyInteger('year_number')->nullable();
            $table->timestamps();
        });
        Schema::create('draft_picks', function (Blueprint $table) {
            $table->id();
            $table->string('year');
            $table->unsignedTinyInteger('round')->default(1);
            $table->unsignedSmallInteger('pick_number')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->unsignedBigInteger('original_team_id')->nullable();
            $table->unsignedBigInteger('player_id')->nullable();
            $table->string('notes')->nullable();
            $table->boolean('is_future')->default(false);
            $table->timestamps();
        });
        Schema::create('trades', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('season_id')->nullable();
            $table->text('description')->nullable();
            $table->string('status')->default('completed');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->bigInteger('side_a_total')->nullable();
            $table->bigInteger('side_b_total')->nullable();
            $table->bigInteger('salary_difference')->nullable();
            $table->text('admin_reason')->nullable();
            $table->timestamps();
        });
        Schema::create('trade_teams', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('trade_id');
            $table->unsignedBigInteger('team_id');
            $table->string('review_status')->default('pending');
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();
        });
        Schema::create('trade_players', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('trade_id');
            $table->unsignedBigInteger('player_id');
            $table->unsignedBigInteger('from_team_id');
            $table->unsignedBigInteger('to_team_id');
            $table->timestamps();
        });
        Schema::create('notifications', function (Blueprint $table) {
            $table->id();
            $table->uuid('user_id')->nullable();
            $table->unsignedBigInteger('team_id');
            $table->unsignedBigInteger('trade_id')->nullable();
            $table->string('type', 50);
            $table->string('title');
            $table->text('message')->nullable();
            $table->unsignedBigInteger('game_id')->nullable();
            $table->boolean('is_read')->default(false);
            $table->timestamp('read_at')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });
        Schema::create('trade_draft_picks', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('trade_id');
            $table->unsignedBigInteger('draft_pick_id');
            $table->unsignedBigInteger('from_team_id');
            $table->unsignedBigInteger('to_team_id');
            $table->timestamps();
        });
        Schema::create('transactions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('season_id')->nullable();
            $table->string('type');
            $table->unsignedBigInteger('from_team_id')->nullable();
            $table->unsignedBigInteger('to_team_id')->nullable();
            $table->date('date')->nullable();
            $table->text('notes')->nullable();
            $table->text('description')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });
        Schema::create('transaction_players', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('transaction_id');
            $table->unsignedBigInteger('player_id');
            $table->timestamps();
        });
        Schema::create('accounts', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('password_hash')->nullable();
            $table->string('role')->nullable();
            $table->unsignedBigInteger('team_id')->nullable();
            $table->string('team_name')->nullable();
        });
    }

    protected function tearDown(): void
    {
        foreach ([
            'transaction_players',
            'transactions',
            'notifications',
            'trade_draft_picks',
            'trade_players',
            'trade_teams',
            'trades',
            'draft_picks',
            'contract_years',
            'contracts',
            'team_rosters',
            'players',
            'seasons',
            'teams',
            'accounts',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        parent::tearDown();
    }

    public function test_two_team_proposal_stays_pending_until_both_teams_accept(): void
    {
        [$teamIds, $seasonId, $playerIds, $pickIds, $teamUser] = $this->createLeagueAssets();
        $controller = new TradeController();
        $request = Request::create('/api/trades', 'POST', [
            'target_team_ids' => [$teamIds[1]],
            'players' => [
                ['player_id' => $playerIds[0], 'to_team_id' => $teamIds[1]],
                ['player_id' => $playerIds[1], 'to_team_id' => $teamIds[0]],
            ],
            'draft_picks' => [
                ['draft_pick_id' => $pickIds[0], 'to_team_id' => $teamIds[1]],
                ['draft_pick_id' => $pickIds[1], 'to_team_id' => $teamIds[0]],
            ],
        ]);
        $request->setUserResolver(fn () => $teamUser);

        $response = $controller->store($request);
        $tradeId = $response->getData(true)['trade']['id'];

        $this->assertSame(201, $response->getStatusCode());
        $this->assertDatabaseHas('notifications', [
            'team_id' => $teamIds[1],
            'trade_id' => $tradeId,
            'type' => 'proposal',
            'title' => 'Trade proposal',
            'is_read' => false,
        ]);
        $recipientUser = new User(['role' => 'team', 'team_id' => $teamIds[1]]);
        $notificationsRequest = Request::create('/api/team/notifications', 'GET');
        $notificationsRequest->setUserResolver(fn () => $recipientUser);
        $notificationResponse = $controller->notifications($notificationsRequest)->getData(true);
        $this->assertSame(1, $notificationResponse['unread_count']);
        $notificationId = DB::table('notifications')
            ->where('team_id', $teamIds[1])
            ->value('id');
        $readRequest = Request::create('/api/team/notifications/'.$notificationId.'/read', 'POST');
        $readRequest->setUserResolver(fn () => $recipientUser);
        $controller->markNotificationRead($readRequest, $notificationId);
        $this->assertDatabaseHas('notifications', [
            'id' => $notificationId,
            'is_read' => true,
        ]);
        $this->assertSame(
            0,
            $controller->notifications($notificationsRequest)->getData(true)['unread_count']
        );
        $this->assertDatabaseHas('trades', ['id' => $tradeId, 'status' => 'pending']);
        $this->assertDatabaseHas('trades', [
            'id' => $tradeId,
            'side_a_total' => 750000,
            'side_b_total' => 830000,
            'salary_difference' => 80000,
        ]);
        $this->assertDatabaseHas('team_rosters', [
            'player_id' => $playerIds[0],
            'season_id' => $seasonId,
            'team_id' => $teamIds[0],
        ]);
        $this->assertDatabaseHas('draft_picks', ['id' => $pickIds[0], 'team_id' => $teamIds[0]]);
        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseHas('trade_teams', [
            'trade_id' => $tradeId,
            'team_id' => $teamIds[0],
            'review_status' => 'accepted',
        ]);
        $this->assertDatabaseHas('trade_teams', [
            'trade_id' => $tradeId,
            'team_id' => $teamIds[1],
            'review_status' => 'pending',
        ]);
        $this->assertSame([], $controller->pending()->getData(true));

        $blockedApproval = false;
        try {
            $controller->approve(new Request(), $tradeId);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $blockedApproval = $exception->getStatusCode() === 409;
        }
        $this->assertTrue($blockedApproval);
        $this->assertDatabaseHas('trades', ['id' => $tradeId, 'status' => 'pending']);

        foreach (array_slice($teamIds, 1, 1) as $teamId) {
            $teamReviewer = new User([
                'name' => 'Reviewer '.$teamId,
                'role' => 'team',
                'team_id' => $teamId,
            ]);
            $reviewRequest = Request::create('/api/team/trades/'.$tradeId.'/review', 'POST', [
                'decision' => 'accepted',
            ]);
            $reviewRequest->setUserResolver(fn () => $teamReviewer);
            $controller->reviewByTeam($reviewRequest, $tradeId);
        }

        $this->assertCount(1, $controller->pending()->getData(true));
        $approval = $controller->approve(new Request(), $tradeId);

        $this->assertSame('approved', $approval->getData(true)['trade']['status']);
        $this->assertDatabaseHas('team_rosters', [
            'player_id' => $playerIds[0],
            'season_id' => $seasonId,
            'team_id' => $teamIds[1],
        ]);
        $this->assertDatabaseHas('team_rosters', [
            'player_id' => $playerIds[1],
            'season_id' => $seasonId,
            'team_id' => $teamIds[0],
        ]);
        $this->assertDatabaseHas('draft_picks', ['id' => $pickIds[0], 'team_id' => $teamIds[1]]);
        $this->assertDatabaseHas('draft_picks', ['id' => $pickIds[1], 'team_id' => $teamIds[0]]);
        $this->assertDatabaseCount('transactions', 2);
        $this->assertDatabaseCount('transaction_players', 2);
    }

    public function test_salary_matching_rules_are_loaded_from_configuration(): void
    {
        $response = (new TradeController())->rules();

        $this->assertSame(
            config('trades.salary_matching'),
            $response->getData(true)['salary_matching']
        );
    }

    public function test_legacy_team_account_resolves_team_name_to_team_id(): void
    {
        [$teamIds, , , , $teamUser] = $this->createLeagueAssets();
        DB::table('accounts')->where('id', $teamUser->id)->update([
            'team_id' => null,
            'team_name' => 'Team 1',
        ]);
        $teamUser->refresh();

        $this->assertSame($teamIds[0], $teamUser->team_id);
        $this->assertSame($teamIds[0], $teamUser->toAuthArray()['team_id']);
        $this->assertSame('Team 1', $teamUser->toAuthArray()['team_name']);
    }

    public function test_trade_proposal_can_include_two_target_teams(): void
    {
        [$teamIds, , $playerIds, $pickIds, $teamUser] = $this->createLeagueAssets();
        $request = Request::create('/api/trades', 'POST', [
            'target_team_ids' => array_slice($teamIds, 1, 2),
            'players' => [
                ['player_id' => $playerIds[0], 'to_team_id' => $teamIds[1]],
                ['player_id' => $playerIds[1], 'to_team_id' => $teamIds[0]],
            ],
            'draft_picks' => [
                ['draft_pick_id' => $pickIds[1], 'to_team_id' => $teamIds[0]],
                ['draft_pick_id' => DB::table('draft_picks')->insertGetId([
                    'year' => '2026',
                    'round' => 1,
                    'team_id' => $teamIds[2],
                ]), 'to_team_id' => $teamIds[0]],
            ],
        ]);
        $request->setUserResolver(fn () => $teamUser);

        $response = (new TradeController())->store($request);

        $this->assertSame(201, $response->getStatusCode());
        $this->assertDatabaseCount('trade_teams', 3);
    }

    public function test_single_trade_target_is_added_to_the_authenticated_proposing_team(): void
    {
        [$teamIds, , $playerIds, , $teamUser] = $this->createLeagueAssets();
        $request = Request::create('/api/trades', 'POST', [
            'target_team_ids' => [$teamIds[1]],
            'players' => [
                ['player_id' => $playerIds[0], 'to_team_id' => $teamIds[1]],
                ['player_id' => $playerIds[1], 'to_team_id' => $teamIds[0]],
            ],
        ]);
        $request->setUserResolver(fn () => $teamUser);

        $response = (new TradeController())->store($request);
        $tradeId = $response->getData(true)['trade']['id'];

        $this->assertDatabaseCount('trade_teams', 2);
        $this->assertDatabaseHas('trade_teams', [
            'trade_id' => $tradeId,
            'team_id' => $teamIds[0],
            'review_status' => 'accepted',
        ]);
        $this->assertDatabaseHas('trade_teams', [
            'trade_id' => $tradeId,
            'team_id' => $teamIds[1],
            'review_status' => 'pending',
        ]);
    }

    public function test_salary_mismatch_is_saved_as_an_admin_approval_warning(): void
    {
        [$teamIds, , $playerIds, , $teamUser] = $this->createLeagueAssets();
        $contractId = DB::table('contracts')->where('player_id', $playerIds[1])->value('id');
        DB::table('contract_years')
            ->where('contract_id', $contractId)
            ->update(['salary' => 850000]);

        $request = Request::create('/api/trades', 'POST', [
            'target_team_ids' => [$teamIds[1]],
            'players' => [
                ['player_id' => $playerIds[0], 'to_team_id' => $teamIds[1]],
                ['player_id' => $playerIds[1], 'to_team_id' => $teamIds[0]],
            ],
        ]);
        $request->setUserResolver(fn () => $teamUser);

        $controller = new TradeController();
        $tradeId = $controller->store($request)->getData(true)['trade']['id'];
        $reviewer = new User(['name' => 'Other team', 'role' => 'team', 'team_id' => $teamIds[1]]);
        $reviewRequest = Request::create('/api/team/trades/'.$tradeId.'/review', 'POST', ['decision' => 'accepted']);
        $reviewRequest->setUserResolver(fn () => $reviewer);
        $controller->reviewByTeam($reviewRequest, $tradeId);

        $pending = $controller->pending()->getData(true);
        $this->assertSame($tradeId, $pending[0]['id']);
        $this->assertContains('Team salaries do not match within the configured trade tolerance.', $pending[0]['approval_warnings']);
    }

    public function test_salary_matching_uses_the_million_tolerance_for_the_larger_side(): void
    {
        [$teamIds, , $playerIds, , $teamUser] = $this->createLeagueAssets();
        $salaries = [950000, 1020000];
        foreach ($playerIds as $index => $playerId) {
            $contractId = DB::table('contracts')->where('player_id', $playerId)->value('id');
            DB::table('contract_years')
                ->where('contract_id', $contractId)
                ->update(['salary' => $salaries[$index]]);
        }

        $request = Request::create('/api/trades', 'POST', [
            'target_team_ids' => [$teamIds[1]],
            'players' => [
                ['player_id' => $playerIds[0], 'to_team_id' => $teamIds[1]],
                ['player_id' => $playerIds[1], 'to_team_id' => $teamIds[0]],
            ],
        ]);
        $request->setUserResolver(fn () => $teamUser);

        $response = (new TradeController())->store($request);

        $this->assertSame(201, $response->getStatusCode());
        $this->assertSame(70000, $response->getData(true)['trade']['salary_difference']);
    }

    public function test_proposer_cannot_be_submitted_or_selected_as_a_target(): void
    {
        [$teamIds, , $playerIds, , $teamUser] = $this->createLeagueAssets();
        $controller = new TradeController();

        $selfTargetRequest = Request::create('/api/trades', 'POST', [
            'target_team_ids' => [$teamIds[0], $teamIds[1]],
            'players' => [['player_id' => $playerIds[0], 'to_team_id' => $teamIds[1]]],
        ]);
        $selfTargetRequest->setUserResolver(fn () => $teamUser);

        try {
            $controller->store($selfTargetRequest);
            $this->fail('The account team must not be selectable as a target.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertArrayHasKey('target_team_ids', $exception->errors());
        }

        $forgedProposerRequest = Request::create('/api/trades', 'POST', [
            'teams' => [$teamIds[1], $teamIds[2]],
            'target_team_ids' => [$teamIds[2]],
            'players' => [['player_id' => $playerIds[0], 'to_team_id' => $teamIds[2]]],
        ]);
        $forgedProposerRequest->setUserResolver(fn () => $teamUser);

        try {
            $controller->store($forgedProposerRequest);
            $this->fail('A team account must not submit a proposer team ID.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertArrayHasKey('teams', $exception->errors());
        }
    }

    public function test_rejected_team_review_prevents_admin_approval(): void
    {
        [$teamIds, $seasonId, $playerIds, $pickIds, $teamUser] = $this->createLeagueAssets();
        $request = Request::create('/api/trades', 'POST', [
            'target_team_ids' => [$teamIds[1]],
            'players' => [
                ['player_id' => $playerIds[0], 'to_team_id' => $teamIds[1]],
                ['player_id' => $playerIds[1], 'to_team_id' => $teamIds[0]],
            ],
            'draft_picks' => [['draft_pick_id' => $pickIds[0], 'to_team_id' => $teamIds[1]]],
        ]);
        $request->setUserResolver(fn () => $teamUser);
        $controller = new TradeController();
        $tradeId = $controller->store($request)->getData(true)['trade']['id'];

        $reviewer = new User(['name' => 'Other team', 'role' => 'team', 'team_id' => $teamIds[1]]);
        $reviewRequest = Request::create('/api/team/trades/'.$tradeId.'/review', 'POST', [
            'decision' => 'rejected',
        ]);
        $reviewRequest->setUserResolver(fn () => $reviewer);
        $controller->reviewByTeam($reviewRequest, $tradeId);

        $this->assertDatabaseHas('trades', ['id' => $tradeId, 'status' => 'declined']);
        $this->assertDatabaseHas('trade_teams', [
            'trade_id' => $tradeId,
            'team_id' => $teamIds[1],
            'review_status' => 'rejected',
        ]);
        $this->assertSame([], $controller->pending()->getData(true));
        $this->assertDatabaseHas('team_rosters', [
            'player_id' => $playerIds[0],
            'season_id' => $seasonId,
            'team_id' => $teamIds[0],
        ]);
        $this->assertDatabaseHas('draft_picks', ['id' => $pickIds[0], 'team_id' => $teamIds[0]]);
        $this->assertDatabaseCount('transactions', 0);
    }

    public function test_only_a_participating_team_can_review_a_proposal(): void
    {
        [$teamIds, , $playerIds, , $teamUser] = $this->createLeagueAssets();
        $request = Request::create('/api/trades', 'POST', [
            'target_team_ids' => [$teamIds[1]],
            'players' => [
                ['player_id' => $playerIds[0], 'to_team_id' => $teamIds[1]],
                ['player_id' => $playerIds[1], 'to_team_id' => $teamIds[0]],
            ],
        ]);
        $request->setUserResolver(fn () => $teamUser);
        $controller = new TradeController();
        $tradeId = $controller->store($request)->getData(true)['trade']['id'];

        $nonParticipant = new User([
            'name' => 'Unrelated team',
            'role' => 'team',
            'team_id' => $teamIds[2],
        ]);
        $reviewRequest = Request::create('/api/team/trades/'.$tradeId.'/review', 'POST', [
            'decision' => 'accepted',
        ]);
        $reviewRequest->setUserResolver(fn () => $nonParticipant);

        try {
            $controller->reviewByTeam($reviewRequest, $tradeId);
            $this->fail('A non-participating team must not review a trade.');
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        $this->assertDatabaseHas('trades', ['id' => $tradeId, 'status' => 'pending']);
        $this->assertFalse(
            DB::table('trade_teams')
                ->where('trade_id', $tradeId)
                ->where('team_id', $teamIds[2])
                ->exists()
        );
    }

    public function test_declining_a_proposal_leaves_rosters_and_picks_unchanged(): void
    {
        [$teamIds, $seasonId, $playerIds, $pickIds, $teamUser] = $this->createLeagueAssets();
        $request = Request::create('/api/trades', 'POST', [
            'target_team_ids' => [$teamIds[1]],
            'players' => [
                ['player_id' => $playerIds[0], 'to_team_id' => $teamIds[1]],
                ['player_id' => $playerIds[1], 'to_team_id' => $teamIds[0]],
            ],
            'draft_picks' => [['draft_pick_id' => $pickIds[0], 'to_team_id' => $teamIds[1]]],
        ]);
        $request->setUserResolver(fn () => $teamUser);
        $tradeId = (new TradeController())->store($request)->getData(true)['trade']['id'];

        $reviewer = new User(['name' => 'Other team', 'role' => 'team', 'team_id' => $teamIds[1]]);
        $reviewRequest = Request::create('/api/team/trades/'.$tradeId.'/review', 'POST', ['decision' => 'accepted']);
        $reviewRequest->setUserResolver(fn () => $reviewer);
        $controller = new TradeController();
        $controller->reviewByTeam($reviewRequest, $tradeId);
        $adminRequest = Request::create('/api/trades/'.$tradeId.'/decline', 'POST', ['reason' => 'Roster issue']);
        $response = $controller->decline($adminRequest, $tradeId);

        $this->assertSame('rejected_by_admin', $response->getData(true)['trade']['status']);
        $this->assertSame('Roster issue', $response->getData(true)['trade']['admin_reason']);
        $this->assertDatabaseHas('team_rosters', [
            'player_id' => $playerIds[0],
            'season_id' => $seasonId,
            'team_id' => $teamIds[0],
        ]);
        $this->assertDatabaseHas('draft_picks', ['id' => $pickIds[0], 'team_id' => $teamIds[0]]);
        $this->assertDatabaseCount('transactions', 0);
    }

    private function createLeagueAssets(): array
    {
        $teamIds = [];
        for ($index = 1; $index <= 4; $index++) {
            $teamIds[] = DB::table('teams')->insertGetId(['name' => 'Team '.$index]);
        }
        $seasonId = DB::table('seasons')->insertGetId(['name' => '2026', 'is_current' => true]);
        $playerIds = [];
        $pickIds = [];

        foreach ([0, 1] as $index => $teamIndex) {
            $playerIds[] = DB::table('players')->insertGetId([
                'first_name' => 'Player',
                'last_name' => (string) ($index + 1),
            ]);
            DB::table('team_rosters')->insert([
                'team_id' => $teamIds[$teamIndex],
                'player_id' => $playerIds[$index],
                'season_id' => $seasonId,
            ]);
            $contractId = DB::table('contracts')->insertGetId([
                'team_id' => $teamIds[$teamIndex],
                'player_id' => $playerIds[$index],
                'type' => 'player',
                'is_active' => true,
            ]);
            DB::table('contract_years')->insert([
                'contract_id' => $contractId,
                'season_id' => $seasonId,
                'salary' => $index === 0 ? 750000 : 830000,
                'year_number' => 1,
            ]);
            $pickIds[] = DB::table('draft_picks')->insertGetId([
                'year' => '2026',
                'round' => 1,
                'team_id' => $teamIds[$teamIndex],
            ]);
        }

        foreach ([0, 1, 2] as $teamIndex) {
            $rosterPlayers = $teamIndex === 2 ? 13 : 12;
            for ($index = 0; $index < $rosterPlayers; $index++) {
                $playerId = DB::table('players')->insertGetId([
                    'first_name' => 'Roster',
                    'last_name' => $teamIndex.'-'.$index,
                ]);
                DB::table('team_rosters')->insert([
                    'team_id' => $teamIds[$teamIndex],
                    'player_id' => $playerId,
                    'season_id' => $seasonId,
                ]);
                $contractId = DB::table('contracts')->insertGetId([
                    'team_id' => $teamIds[$teamIndex],
                    'player_id' => $playerId,
                    'type' => 'player',
                    'is_active' => true,
                ]);
                DB::table('contract_years')->insert([
                    'contract_id' => $contractId,
                    'season_id' => $seasonId,
                    'salary' => 0,
                    'year_number' => 1,
                ]);
            }
        }

        $accountId = DB::table('accounts')->insertGetId([
            'name' => 'Team account',
            'role' => 'team',
            'team_id' => $teamIds[0],
        ]);
        $teamUser = User::query()->findOrFail($accountId);

        return [$teamIds, $seasonId, $playerIds, $pickIds, $teamUser];
    }
}