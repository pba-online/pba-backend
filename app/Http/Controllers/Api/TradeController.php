<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Contract;
use App\Models\DraftPick;
use App\Models\Season;
use App\Models\TeamRoster;
use App\Models\Trade;
use App\Models\TradeDraftPick;
use App\Models\TradeNotification;
use App\Models\TradePlayer;
use App\Models\TradeTeam;
use App\Models\Transaction;
use App\Models\Team;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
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
        $contractQuery = Contract::query()
            ->with('years')
            ->whereIn('team_id', $teamIds);
        if (Schema::hasColumn('contracts', 'type')) {
            $contractQuery->where('type', 'player');
        } elseif (Schema::hasColumn('contracts', 'player_id')) {
            $contractQuery->whereNotNull('player_id');
        }
        if (Schema::hasColumn('contracts', 'status')) {
            $contractQuery->where('status', 'active');
        } elseif (Schema::hasColumn('contracts', 'is_active')) {
            $contractQuery->where('is_active', true);
        }
        $contracts = $contractQuery->get()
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
            $salary ??= 0;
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

        $proposerTeamId = $isTeamAccount ? (int) $user->team_id : null;
        $trade = DB::transaction(function () use (
            $request,
            $teamIds,
            $moves,
            $pickMoves,
            $validated,
            $seasonId,
            $sideATotal,
            $sideBTotal,
            $salaryDifference,
            $proposerTeamId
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
                    'review_status' => $teamId === $proposerTeamId ? 'accepted' : 'pending',
                    'reviewed_at' => $teamId === $proposerTeamId ? now() : null,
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

            $trade->load([
                'teams.team',
                'players.player',
                'players.fromTeam',
                'players.toTeam',
                'draftPicks.draftPick',
                'draftPicks.fromTeam',
                'draftPicks.toTeam',
                'creator',
            ]);

            $proposerName = $proposerTeamId
                ? (Team::query()->find($proposerTeamId)?->name ?? 'Another team')
                : 'The league office';
            $this->notifyTeams(
                $trade,
                'proposal',
                $proposerName.' proposed a trade.',
                $proposerTeamId
            );

            return $trade;
        });

        return response()->json([
            'message' => 'Trade proposal submitted. Every participating team must accept before admin review.',
            'trade' => $trade,
        ], 201);
    }

    public function pending(): JsonResponse
    {
        $trades = Trade::query()
            ->where('status', 'pending_admin_approval')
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
            ->map(fn (Trade $trade) => [
                ...$this->formatTrade($trade),
                'approval_warnings' => $this->approvalWarnings($trade),
            ]);

        return response()->json($trades);
    }

    public function teamTrades(Request $request): JsonResponse
    {
        $teamId = (int) $request->user()->team_id;
        if (! $teamId) {
            abort(403, 'This account is not associated with a team.');
        }

        $trades = Trade::query()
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

    public function notifications(Request $request): JsonResponse
    {
        $teamId = (int) $request->user()->team_id;
        abort_unless($teamId, 403, 'This account is not associated with a team.');

        $notifications = TradeNotification::query()
            ->where('team_id', $teamId)
            ->with('trade')
            ->latest()
            ->limit(30)
            ->get()
            ->map(fn (TradeNotification $notification) => [
                'id' => $notification->id,
                'trade_id' => $notification->trade_id,
                'type' => $notification->type,
                'title' => $notification->title,
                'message' => $notification->message,
                'is_read' => $notification->is_read,
                'read_at' => $notification->read_at,
                'created_at' => $notification->created_at,
                'status' => $notification->trade?->status,
            ]);

        return response()->json([
            'unread_count' => TradeNotification::query()
                ->where('team_id', $teamId)
                ->where('is_read', false)
                ->count(),
            'notifications' => $notifications,
        ]);
    }

    public function markNotificationRead(Request $request, int $id): JsonResponse
    {
        $teamId = (int) $request->user()->team_id;
        abort_unless($teamId, 403, 'This account is not associated with a team.');

        $notification = TradeNotification::query()
            ->where('team_id', $teamId)
            ->findOrFail($id);
        if (! $notification->is_read) {
            $notification->update([
                'is_read' => true,
                'read_at' => now(),
            ]);
        }

        return response()->json(['message' => 'Notification marked as read.']);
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

            $teamName = Team::query()->find($teamId)?->name ?? 'A team';
            $this->notifyTeams(
                $trade,
                'team_review',
                $teamName.' '.($validated['decision'] === 'accepted' ? 'accepted' : 'declined').' the trade proposal.'
            );

            if ($validated['decision'] === 'rejected') {
                $trade->update(['status' => 'declined']);
            } elseif (! TradeTeam::query()
                ->where('trade_id', $trade->id)
                ->where('review_status', '!=', 'accepted')
                ->exists()) {
                $trade->update(['status' => 'pending_admin_approval']);
                $this->notifyTeams(
                    $trade,
                    'pending_admin_approval',
                    'All teams accepted the trade. It is pending admin approval.'
                );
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
        $validated = $request->validate([
            'override' => ['sometimes', 'boolean'],
        ]);
        $trade = DB::transaction(function () use ($request, $id, $validated) {
            $trade = Trade::query()->lockForUpdate()->findOrFail($id);
            if ($trade->status !== 'pending_admin_approval') {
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

            $trade->load([
                'teams.team',
                'players.player',
                'players.fromTeam',
                'players.toTeam',
                'draftPicks.draftPick',
                'draftPicks.fromTeam',
                'draftPicks.toTeam',
                'creator',
            ]);
            $warnings = $this->approvalWarnings($trade);
            if ($warnings !== [] && ! ($validated['override'] ?? false)) {
                throw new HttpResponseException(response()->json([
                    'message' => 'This trade breaks one or more roster or salary rules. Confirm an override to continue.',
                    'warnings' => $warnings,
                ], 422));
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

            $trade = $trade->fresh()->load([
                'teams.team',
                'players.player',
                'players.fromTeam',
                'players.toTeam',
                'draftPicks.draftPick',
                'draftPicks.fromTeam',
                'draftPicks.toTeam',
                'creator',
            ]);
            $this->notifyTeams($trade, 'approved', 'The admin approved the trade. Player and asset transfers are complete.');

            return $trade;
        });

        return response()->json([
            'message' => 'Trade approved.',
            'trade' => $this->formatTrade($trade),
        ]);
    }

    public function decline(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);
        $trade = DB::transaction(function () use ($id, $data) {
            $trade = Trade::query()->lockForUpdate()->findOrFail($id);
            if ($trade->status !== 'pending_admin_approval') {
                abort(409, 'This trade has already been reviewed.');
            }
            $trade->update([
                'status' => 'rejected_by_admin',
                'admin_reason' => $data['reason'] ?? null,
            ]);
            $trade = $trade->fresh()->load(['teams.team', 'creator']);
            $message = 'The admin rejected the trade.';
            if (! empty($data['reason'])) {
                $message .= ' Reason: '.$data['reason'];
            }
            $this->notifyTeams($trade, 'rejected_by_admin', $message);

            return $trade;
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

    private function notifyTeams(Trade $trade, string $type, string $message, ?int $exceptTeamId = null): void
    {
        $title = match ($type) {
            'proposal' => 'Trade proposal',
            'team_review' => 'Trade proposal updated',
            'pending_admin_approval' => 'Trade pending admin approval',
            'approved' => 'Trade approved',
            'rejected_by_admin' => 'Trade rejected',
            default => 'Trade update',
        };

        TradeTeam::query()
            ->where('trade_id', $trade->id)
            ->when($exceptTeamId, fn ($query) => $query->where('team_id', '!=', $exceptTeamId))
            ->get()
            ->each(fn (TradeTeam $entry) => TradeNotification::query()->create([
                'team_id' => $entry->team_id,
                'trade_id' => $trade->id,
                'type' => $type,
                'title' => $title,
                'message' => $message,
                'is_read' => false,
                'created_at' => now(),
            ]));
    }

    private function approvalWarnings(Trade $trade): array
    {
        $trade->loadMissing(['teams', 'players.player', 'draftPicks']);
        $teamIds = $trade->teams->pluck('team_id')->map(fn ($id) => (int) $id)->all();
        $seasonId = $trade->season_id;
        $rosters = TeamRoster::query()
            ->where('season_id', $seasonId)
            ->whereIn('team_id', $teamIds)
            ->get()
            ->groupBy('team_id');
        $contractQuery = Contract::query()
            ->with('years')
            ->whereIn('team_id', $teamIds);
        if (Schema::hasColumn('contracts', 'type')) {
            $contractQuery->where('type', 'player');
        } elseif (Schema::hasColumn('contracts', 'player_id')) {
            $contractQuery->whereNotNull('player_id');
        }
        if (Schema::hasColumn('contracts', 'status')) {
            $contractQuery->where('status', 'active');
        } elseif (Schema::hasColumn('contracts', 'is_active')) {
            $contractQuery->where('is_active', true);
        }
        $contracts = $contractQuery->get()
            ->keyBy(fn (Contract $contract) => $contract->team_id.':'.$contract->player_id);
        $payroll = array_fill_keys($teamIds, 0);
        $outgoingSalary = array_fill_keys($teamIds, 0);
        $incomingSalary = array_fill_keys($teamIds, 0);
        $outgoingPlayers = array_fill_keys($teamIds, 0);
        $incomingPlayers = array_fill_keys($teamIds, 0);
        $warnings = [];

        foreach ($teamIds as $teamId) {
            foreach ($rosters->get($teamId, collect()) as $roster) {
                $salary = $this->contractSalary(
                    $contracts->get($teamId.':'.$roster->player_id),
                    $seasonId
                );
                $payroll[$teamId] += $salary ?? 0;
            }
        }

        foreach ($trade->players as $move) {
            $fromTeamId = (int) $move->from_team_id;
            $toTeamId = (int) $move->to_team_id;
            $salary = $this->contractSalary(
                $contracts->get($fromTeamId.':'.$move->player_id),
                $seasonId
            );
            if ($salary === null) {
                $warnings[] = 'Salary is missing for '.($move->player?->name ?? 'player '.$move->player_id).'.';
                $salary = 0;
            }
            $outgoingSalary[$fromTeamId] += $salary;
            $incomingSalary[$toTeamId] += $salary;
            $outgoingPlayers[$fromTeamId]++;
            $incomingPlayers[$toTeamId]++;
        }

        $teamNames = Team::query()->whereIn('id', $teamIds)->pluck('name', 'id');
        $rosterMin = (int) config('trades.roster_min');
        $rosterMax = (int) config('trades.roster_max');
        $salaryCap = (int) config('trades.salary_cap');
        $hardCap = (int) config('trades.hard_cap');
        foreach ($teamIds as $teamId) {
            $teamName = $teamNames[$teamId] ?? 'Team '.$teamId;
            $currentRosterCount = $rosters->get($teamId, collect())->count();
            $rosterAfter = $currentRosterCount - $outgoingPlayers[$teamId] + $incomingPlayers[$teamId];
            $payrollAfter = $payroll[$teamId] - $outgoingSalary[$teamId] + $incomingSalary[$teamId];
            if ($rosterAfter < $rosterMin || $rosterAfter > $rosterMax) {
                $warnings[] = $teamName.' would have '.$rosterAfter.' rostered players; allowed range is '.$rosterMin.'–'.$rosterMax.'.';
            }
            if ($payrollAfter > $salaryCap) {
                $warnings[] = $teamName.' would exceed the salary cap.';
            }
            if ($payrollAfter > $hardCap) {
                $warnings[] = $teamName.' would exceed the hard cap.';
            }
        }

        if ($teamIds !== []) {
            $sideATotal = $outgoingSalary[$teamIds[0]] ?? 0;
            $sideBTotal = array_sum(array_slice($outgoingSalary, 1, null, true));
            $difference = abs($sideATotal - $sideBTotal);
            $matchingRules = config('trades.salary_matching');
            $largerTotal = max($sideATotal, $sideBTotal);
            $allowedDifference = $largerTotal < $matchingRules['match_threshold']
                ? $matchingRules['tolerance_hundreds']
                : $matchingRules['tolerance_millions'];
            if ($difference > $allowedDifference) {
                $warnings[] = 'Team salaries do not match within the configured trade tolerance.';
            }
        }

        return array_values(array_unique($warnings));
    }

    private function formatTrade(Trade $trade): array
    {
        return [
            'id' => $trade->id,
            'status' => $trade->status,
            'description' => $trade->description,
            'created_at' => $trade->created_at,
            'created_by' => $trade->creator?->name,
            'created_by_team_id' => $trade->creator?->team_id,
            'admin_reason' => $trade->admin_reason,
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
