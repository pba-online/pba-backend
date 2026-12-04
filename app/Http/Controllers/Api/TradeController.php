<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Contract;
use App\Models\DraftPick;
use App\Models\Season;
use App\Models\TeamRoster;
use App\Models\Trade;
use App\Models\TradeDraftPick;
use App\Models\TradePlayer;
use App\Models\TradeTeam;
use App\Models\Transaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TradeController extends Controller
{
    public function rules(): JsonResponse
    {
        return response()->json([
            'salary_cap' => config('trades.salary_cap'),
            'hard_cap' => config('trades.hard_cap'),
            'roster_min' => config('trades.roster_min'),
            'roster_max' => config('trades.roster_max'),
            'salary_matching' => config('trades.salary_matching'),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $user = $request->user();
        $isTeamAccount = $user?->role === 'team';
        $validated = $request->validate([
            'teams' => $isTeamAccount
                ? ['prohibited']
                : ['required_without_all:team_ids,target_team_ids', 'array', 'min:2', 'max:3'],
            'teams.*' => ['required', 'integer', 'distinct', 'exists:teams,id'],
            'team_ids' => $isTeamAccount
                ? ['prohibited']
                : ['required_without_all:teams,target_team_ids', 'array', 'min:2', 'max:3'],
            'team_ids.*' => ['required', 'integer', 'distinct', 'exists:teams,id'],
            'target_team_ids' => [
                $isTeamAccount ? 'required' : 'sometimes',
                'array',
                'min:1',
                'max:2',
            ],
            'target_team_ids.*' => ['required', 'integer', 'distinct', 'exists:teams,id'],
            'players' => ['sometimes', 'array'],
            'players.*.player_id' => ['required', 'integer', 'exists:players,id'],
            'players.*.from_team_id' => ['sometimes', 'integer', 'exists:teams,id'],
            'players.*.to_team_id' => ['required', 'integer', 'exists:teams,id'],
            'draft_picks' => ['sometimes', 'array'],
            'draft_picks.*.draft_pick_id' => ['required', 'integer', 'exists:draft_picks,id'],
            'draft_picks.*.from_team_id' => ['sometimes', 'integer', 'exists:teams,id'],
            'draft_picks.*.to_team_id' => ['required', 'integer', 'exists:teams,id'],
            'moves' => ['sometimes', 'array'],
            'moves.*.player_id' => ['required', 'integer', 'exists:players,id'],
            'moves.*.from_team_id' => ['required', 'integer', 'exists:teams,id'],
            'moves.*.to_team_id' => ['required', 'integer', 'exists:teams,id'],
            'pick_moves' => ['sometimes', 'array'],
            'pick_moves.*.draft_pick_id' => ['required', 'integer', 'exists:draft_picks,id'],
            'pick_moves.*.from_team_id' => ['required', 'integer', 'exists:teams,id'],
            'pick_moves.*.to_team_id' => ['required', 'integer', 'exists:teams,id'],
            'description' => ['nullable', 'string', 'max:2000'],
        ]);

        $targetTeamIds = array_map('intval', $validated['target_team_ids'] ?? []);
        if ($isTeamAccount) {
            if (! $user->team_id) {
                abort(403, 'This account is not associated with a team.');
            }
            if (in_array((int) $user->team_id, $targetTeamIds, true)) {
                throw ValidationException::withMessages([
                    'target_team_ids' => 'Your assigned team cannot be selected as a trade target.',
                ]);
            }
            $teamIds = [(int) $user->team_id, ...$targetTeamIds];
        } else {
            $teamIds = array_map('intval', $validated['team_ids'] ?? $validated['teams'] ?? $targetTeamIds);
        }
        if (count(array_unique($teamIds)) !== count($teamIds)) {
            throw ValidationException::withMessages([
                $isTeamAccount ? 'target_team_ids' : 'teams' => 'Select each team only once.',
            ]);
        }
        if (count($teamIds) < 2 || count($teamIds) > 3) {
            throw ValidationException::withMessages([
                $isTeamAccount ? 'target_team_ids' : 'teams' => 'A trade must include two or three teams.',
            ]);
        }

        $season = Season::current();
        $seasonId = $season?->id;
        $moves = [];
        $pickMoves = [];
        $seenPlayers = [];
        $seenPicks = [];

        foreach (array_merge($validated['players'] ?? [], $validated['moves'] ?? []) as $row) {
            $playerId = (int) $row['player_id'];
            $toTeamId = (int) $row['to_team_id'];
            $roster = $seasonId
                ? TeamRoster::query()
                    ->where('player_id', $playerId)
                    ->where('season_id', $seasonId)
                    ->first()
                : null;
            $fromTeamId = (int) ($roster?->team_id ?? 0);

            if (! $fromTeamId || (isset($row['from_team_id']) && (int) $row['from_team_id'] !== $fromTeamId)) {
                throw ValidationException::withMessages(['players' => 'A proposed player is not on the submitted roster.']);
            }
            $this->assertTradeMove($teamIds, $fromTeamId, $toTeamId, $seenPlayers, $playerId, 'players');
            $moves[] = [
                'player_id' => $playerId,
                'from_team_id' => $fromTeamId,
                'to_team_id' => $toTeamId,
            ];
        }

        foreach (array_merge($validated['draft_picks'] ?? [], $validated['pick_moves'] ?? []) as $row) {
            $pickId = (int) $row['draft_pick_id'];
            $toTeamId = (int) $row['to_team_id'];
            $pick = DraftPick::query()->find($pickId);
            $fromTeamId = (int) ($pick?->team_id ?? 0);

            if (! $fromTeamId || (isset($row['from_team_id']) && (int) $row['from_team_id'] !== $fromTeamId)) {
                throw ValidationException::withMessages(['draft_picks' => 'A proposed draft pick is not owned by the submitted team.']);
            }
            $this->assertTradeMove($teamIds, $fromTeamId, $toTeamId, $seenPicks, $pickId, 'draft_picks');
            $pickMoves[] = [
                'draft_pick_id' => $pickId,
                'from_team_id' => $fromTeamId,
                'to_team_id' => $toTeamId,
            ];
        }

        if ($moves === [] && $pickMoves === []) {
            throw ValidationException::withMessages(['trade' => 'Trade must include players or draft picks.']);
        }

        $playerCounts = array_fill_keys($teamIds, 0);
        $itemCounts = array_fill_keys($teamIds, 0);
        $currentPayroll = array_fill_keys($teamIds, 0);
        $outgoingSalary = array_fill_keys($teamIds, 0);
        $incomingSalary = array_fill_keys($teamIds, 0);
        $incomingPlayers = array_fill_keys($teamIds, 0);
        $rosters = TeamRoster::query()
            ->where('season_id', $seasonId)
            ->whereIn('team_id', $teamIds)
            ->get()
            ->groupBy('team_id');
        $contracts = Contract::query()
            ->with('years')
            ->where('type', 'player')
            ->where('is_active', true)
            ->whereIn('team_id', $teamIds)
            ->get()
            ->keyBy(fn (Contract $contract) => $contract->team_id.':'.$contract->player_id);

        foreach ($teamIds as $teamId) {
            foreach ($rosters->get($teamId, collect()) as $roster) {
                $salary = $this->contractSalary(
                    $contracts->get($teamId.':'.$roster->player_id),
                    $seasonId
                );
                $currentPayroll[$teamId] += $salary ?? 0;
            }
        }

        foreach ($moves as $move) {
            $fromTeamId = $move['from_team_id'];
            $playerCounts[$fromTeamId]++;
            $itemCounts[$fromTeamId]++;
            $contract = $contracts->get($fromTeamId.':'.$move['player_id']);
            $salary = $this->contractSalary($contract, $seasonId);
            if ($salary === null) {
                throw ValidationException::withMessages([
                    'salary_matching' => 'A player salary is missing, so this trade cannot be validated.',
                ]);
            }
            $outgoingSalary[$fromTeamId] += $salary;
            $incomingSalary[$move['to_team_id']] += $salary;
            $incomingPlayers[$move['to_team_id']]++;
        }

        foreach ($pickMoves as $move) {
            $itemCounts[$move['from_team_id']]++;
        }

        foreach ($teamIds as $teamId) {
            if ($itemCounts[$teamId] === 0) {
                throw ValidationException::withMessages([
                    'trade' => 'Every participating team must offer at least one player or draft pick.',
                ]);
            }
        }

        $sideATotal = $outgoingSalary[$teamIds[0]];
        $sideBTotal = array_sum(array_slice($outgoingSalary, 1, null, true));
        $salaryDifference = abs($sideATotal - $sideBTotal);
        $salaryRules = config('trades.salary_matching');
        $largerTotal = max($sideATotal, $sideBTotal);
        $allowedDifference = $largerTotal < $salaryRules['match_threshold']
            ? $salaryRules['tolerance_hundreds']
            : $salaryRules['tolerance_millions'];

        if ($salaryDifference > $allowedDifference) {
            throw ValidationException::withMessages([
                'salary_matching' => sprintf(
                    'Salaries not matched: difference is ₱%s. Maximum allowed is ₱%s.',
                    number_format($salaryDifference),
                    number_format($allowedDifference)
                ),
            ]);
        }

        $rosterMinimum = (int) config('trades.roster_min');
        $rosterMaximum = (int) config('trades.roster_max');
        $hardCap = (int) config('trades.hard_cap');
        foreach ($teamIds as $teamId) {
            $payrollAfter = $currentPayroll[$teamId] - $outgoingSalary[$teamId] + $incomingSalary[$teamId];
            if ($payrollAfter > $hardCap) {
                throw ValidationException::withMessages([
                    'hard_cap' => 'Exceeds hard cap for team '.$teamId.'.',
                ]);
            }

            $rosterAfter = $rosters->get($teamId, collect())->count()
                - $playerCounts[$teamId] + $incomingPlayers[$teamId];
            if ($rosterAfter < $rosterMinimum || $rosterAfter > $rosterMaximum) {
                throw ValidationException::withMessages([
                    'roster' => 'Roster after the trade must be between '.$rosterMinimum.' and '.$rosterMaximum.' players for team '.$teamId.'.',
                ]);
            }
        }

        $trade = DB::transaction(function () use (
            $request,
            $teamIds,
            $moves,
            $pickMoves,
            $validated,
            $seasonId,
            $sideATotal,
            $sideBTotal,
            $salaryDifference
        ) {
            $trade = Trade::query()->create([
                'season_id' => $seasonId,
                'description' => $validated['description'] ?? null,
                'status' => 'pending',
                'created_by' => $request->user()?->id,
                'side_a_total' => $sideATotal,
                'side_b_total' => $sideBTotal,
                'salary_difference' => $salaryDifference,
            ]);

            foreach ($teamIds as $teamId) {
                TradeTeam::query()->create([
                    'trade_id' => $trade->id,
                    'team_id' => $teamId,
                ]);
            }

            foreach ($moves as $move) {
                $playerId = (int) $move['player_id'];
                $from = (int) $move['from_team_id'];
                $to = (int) $move['to_team_id'];

                TradePlayer::query()->create([
                    'trade_id' => $trade->id,
                    'player_id' => $playerId,
                    'from_team_id' => $from,
                    'to_team_id' => $to,
                ]);
            }

            foreach ($pickMoves as $move) {
                TradeDraftPick::query()->create([
                    'trade_id' => $trade->id,
                    'draft_pick_id' => $move['draft_pick_id'],
                    'from_team_id' => $move['from_team_id'],
                    'to_team_id' => $move['to_team_id'],
                ]);
            }

            return $trade->load([
                'teams.team',
                'players.player',
                'players.fromTeam',
                'players.toTeam',
                'draftPicks.draftPick',
                'draftPicks.fromTeam',
                'draftPicks.toTeam',
            ]);
        });

        return response()->json([
            'message' => 'Trade proposal submitted. Every participating team must accept before admin review.',
            'trade' => $trade,
        ], 201);
    }

    public function pending(): JsonResponse
    {
        $trades = Trade::query()
            ->where('status', 'pending')
            ->whereHas('teams')
            ->whereDoesntHave('teams', fn ($query) => $query->where('review_status', '!=', 'accepted'))
            ->with([
                'teams.team',
                'players.player',
                'players.fromTeam',
                'players.toTeam',
                'draftPicks.draftPick',
                'draftPicks.fromTeam',
                'draftPicks.toTeam',
                'creator',
            ])
            ->orderBy('created_at')
            ->get()
            ->map(fn (Trade $trade) => $this->formatTrade($trade));

        return response()->json($trades);
    }

    public function teamTrades(Request $request): JsonResponse
    {
        $teamId = (int) $request->user()->team_id;
        if (! $teamId) {
            abort(403, 'This account is not associated with a team.');
        }

        $trades = Trade::query()
            ->where('status', 'pending')
            ->whereHas('teams', fn ($query) => $query->where('team_id', $teamId))
            ->with([
                'teams.team',
                'players.player',
                'players.fromTeam',
                'players.toTeam',
                'draftPicks.draftPick',
                'draftPicks.fromTeam',
                'draftPicks.toTeam',
                'creator',
            ])
            ->orderBy('created_at')
            ->get()
            ->map(fn (Trade $trade) => $this->formatTrade($trade));

        return response()->json($trades);
    }

    public function reviewByTeam(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'decision' => ['required', 'in:accepted,rejected'],
        ]);
        $teamId = (int) $request->user()->team_id;
        if (! $teamId) {
            abort(403, 'This account is not associated with a team.');
        }

        $trade = DB::transaction(function () use ($id, $teamId, $validated) {
            $trade = Trade::query()->lockForUpdate()->findOrFail($id);
            if ($trade->status !== 'pending') {
                abort(409, 'This trade is no longer awaiting team review.');
            }

            $membership = TradeTeam::query()
                ->where('trade_id', $trade->id)
                ->where('team_id', $teamId)
                ->lockForUpdate()
                ->first();

            if (! $membership) {
                abort(403, 'Your team is not part of this trade.');
            }
            if ($membership->review_status !== 'pending') {
                abort(409, 'Your team has already reviewed this trade.');
            }

            $membership->update([
                'review_status' => $validated['decision'],
                'reviewed_at' => now(),
            ]);

            if ($validated['decision'] === 'rejected') {
                $trade->update(['status' => 'rejected']);
            }

            return $trade->fresh()->load([
                'teams.team',
                'players.player',
                'players.fromTeam',
                'players.toTeam',
                'draftPicks.draftPick',
                'draftPicks.fromTeam',
                'draftPicks.toTeam',
                'creator',
            ]);
        });

        return response()->json([
            'message' => $validated['decision'] === 'accepted'
                ? 'Your team accepted the trade proposal.'
                : 'Your team rejected the trade proposal.',
            'trade' => $this->formatTrade($trade),
        ]);
    }

    public function approve(Request $request, int $id): JsonResponse
    {
        $trade = DB::transaction(function () use ($request, $id) {
            $trade = Trade::query()->lockForUpdate()->findOrFail($id);
            if ($trade->status !== 'pending') {
                abort(409, 'This trade has already been reviewed.');
            }
            $teamCount = TradeTeam::query()->where('trade_id', $trade->id)->count();
            if ($teamCount < 2 || $teamCount > 3
                || TradeTeam::query()
                    ->where('trade_id', $trade->id)
                    ->where('review_status', '!=', 'accepted')
                    ->exists()) {
                abort(409, 'Every team in the proposal must accept before admin approval.');
            }

            $movesByTeams = [];
            foreach ($trade->players as $move) {
                $roster = TeamRoster::query()
                    ->where('player_id', $move->player_id)
                    ->where('season_id', $trade->season_id)
                    ->lockForUpdate()
                    ->first();
                if (! $roster || (int) $roster->team_id !== (int) $move->from_team_id) {
                    abort(409, 'A player in this trade is no longer on the proposed team.');
                }

                $roster->update(['team_id' => $move->to_team_id]);
                $key = $move->from_team_id.':'.$move->to_team_id;
                $movesByTeams[$key] ??= [
                    'from_team_id' => $move->from_team_id,
                    'to_team_id' => $move->to_team_id,
                    'player_ids' => [],
                    'includes_pick' => false,
                ];
                $movesByTeams[$key]['player_ids'][] = $move->player_id;
            }

            foreach ($trade->draftPicks as $move) {
                $pick = DraftPick::query()->lockForUpdate()->find($move->draft_pick_id);
                if (! $pick || (int) $pick->team_id !== (int) $move->from_team_id) {
                    abort(409, 'A draft pick in this trade is no longer owned by the proposed team.');
                }

                $pick->update(['team_id' => $move->to_team_id]);
                $key = $move->from_team_id.':'.$move->to_team_id;
                $movesByTeams[$key] ??= [
                    'from_team_id' => $move->from_team_id,
                    'to_team_id' => $move->to_team_id,
                    'player_ids' => [],
                    'includes_pick' => false,
                ];
                $movesByTeams[$key]['includes_pick'] = true;
            }

            foreach ($movesByTeams as $move) {
                $transaction = Transaction::query()->create([
                    'season_id' => $trade->season_id,
                    'type' => 'trade',
                    'from_team_id' => $move['from_team_id'],
                    'to_team_id' => $move['to_team_id'],
                    'date' => now()->toDateString(),
                    'notes' => $trade->description ?: ($move['includes_pick'] ? 'Draft pick trade' : null),
                    'description' => $trade->description,
                    'created_by' => $trade->created_by,
                ]);
                if ($move['player_ids'] !== []) {
                    $transaction->players()->attach($move['player_ids']);
                }
            }

            $trade->update(['status' => 'approved']);

            return $trade->fresh()->load([
                'teams.team',
                'players.player',
                'players.fromTeam',
                'players.toTeam',
                'draftPicks.draftPick',
                'draftPicks.fromTeam',
                'draftPicks.toTeam',
                'creator',
            ]);
        });

        return response()->json([
            'message' => 'Trade approved.',
            'trade' => $this->formatTrade($trade),
        ]);
    }

    public function decline(int $id): JsonResponse
    {
        $trade = DB::transaction(function () use ($id) {
            $trade = Trade::query()->lockForUpdate()->findOrFail($id);
            if ($trade->status !== 'pending') {
                abort(409, 'This trade has already been reviewed.');
            }
            $trade->update(['status' => 'declined']);

            return $trade->fresh()->load(['teams.team', 'creator']);
        });

        return response()->json([
            'message' => 'Trade declined.',
            'trade' => $this->formatTrade($trade),
        ]);
    }

    private function assertTradeMove(array $teamIds, int $fromTeamId, int $toTeamId, array &$seenAssets, int $assetId, string $field): void
    {
        if (! in_array($fromTeamId, $teamIds, true) || ! in_array($toTeamId, $teamIds, true) || $fromTeamId === $toTeamId) {
            throw ValidationException::withMessages([$field => 'Each asset must move between two selected teams.']);
        }
        if (isset($seenAssets[$assetId])) {
            throw ValidationException::withMessages([$field => 'An asset can only appear once in a trade.']);
        }
        $seenAssets[$assetId] = true;
    }

    private function contractSalary(?Contract $contract, ?int $seasonId): ?int
    {
        $salaryYear = $seasonId
            ? $contract?->years->firstWhere('season_id', $seasonId)
            : null;
        $salaryYear ??= $contract?->years->sortBy('year_number')->first();

        return $salaryYear?->salary === null ? null : (int) $salaryYear->salary;
    }

    private function formatTrade(Trade $trade): array
    {
        return [
            'id' => $trade->id,
            'status' => $trade->status,
            'description' => $trade->description,
            'created_at' => $trade->created_at,
            'created_by' => $trade->creator?->name,
            'side_a_total' => $trade->side_a_total,
            'side_b_total' => $trade->side_b_total,
            'salary_difference' => $trade->salary_difference,
            'teams' => $trade->teams->map(fn (TradeTeam $entry) => [
                'id' => $entry->team?->id,
                'name' => $entry->team?->name,
                'review_status' => $entry->review_status,
                'reviewed_at' => $entry->reviewed_at,
            ])->values(),
            'players' => $trade->players->map(fn (TradePlayer $move) => [
                'id' => $move->player_id,
                'name' => $move->player?->name,
                'from_team_id' => $move->from_team_id,
                'from_team' => $move->fromTeam?->name,
                'to_team_id' => $move->to_team_id,
                'to_team' => $move->toTeam?->name,
            ])->values(),
            'draft_picks' => $trade->draftPicks->map(fn (TradeDraftPick $move) => [
                'id' => $move->draft_pick_id,
                'label' => $move->draftPick?->label,
                'from_team_id' => $move->from_team_id,
                'from_team' => $move->fromTeam?->name,
                'to_team_id' => $move->to_team_id,
                'to_team' => $move->toTeam?->name,
            ])->values(),
        ];
    }
}
