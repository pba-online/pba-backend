<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Award;
use App\Models\TeamCoach;
use App\Models\TeamRoster;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AwardController extends Controller
{
    private const PLAYER_AWARDS = [
        'season_mvp' => 'Season MVP',
        'rookie_of_the_year' => 'Rookie of the Year',
        'defensive_player_of_the_year' => 'Defensive Player of the Year',
        'sixth_man_of_the_year' => 'Sixth Man of the Year',
        'most_improved_player' => 'Most Improved Player',
    ];

    private const ALL_PBA_TEAMS = [
        'first' => 'All-PBA 1st Team',
        'second' => 'All-PBA 2nd Team',
        'third' => 'All-PBA 3rd Team',
    ];

    public function index(Request $request): JsonResponse
    {
        $seasonId = $request->integer('season_id') ?: null;

        $rows = Award::query()
            ->with(['season', 'player', 'coach', 'team'])
            ->when($seasonId, fn ($q) => $q->where('season_id', $seasonId))
            ->orderByDesc('season_id')
            ->orderBy('name')
            ->get()
            ->map(function (Award $a) {
                $winnerName = $a->player?->name ?? $a->coach?->name;

                return [
                    'id' => $a->id,
                    'name' => $a->name,
                    'award_name' => $a->name,
                    'title' => $a->name,
                    'season_id' => $a->season_id,
                    'season' => $a->season,
                    'season_name' => $a->season?->name,
                    'year' => $a->season?->year,
                    'player' => $a->player ? ['id' => $a->player->id, 'name' => $a->player->name] : null,
                    'coach' => $a->coach ? ['id' => $a->coach->id, 'name' => $a->coach->name] : null,
                    'winner' => $winnerName ? ['name' => $winnerName] : null,
                    'winner_name' => $winnerName,
                    'recipient_name' => $winnerName,
                    'team' => $a->team ? ['id' => $a->team->id, 'name' => $a->team->name] : null,
                    'team_name' => $a->team?->name,
                ];
            });

        return response()->json($rows);
    }

    public function save(Request $request): JsonResponse
    {
        $rules = [
            'season_id' => ['required', 'integer', 'exists:seasons,id'],
            'winners' => ['required', 'array'],
            'winners.coach_of_the_year' => ['nullable', 'integer', 'exists:coaches,id'],
        ];

        foreach (array_keys(self::PLAYER_AWARDS) as $key) {
            $rules["winners.{$key}"] = ['nullable', 'integer', 'exists:players,id'];
        }
        foreach (array_keys(self::ALL_PBA_TEAMS) as $key) {
            $rules["winners.all_pba.{$key}"] = ['required', 'array', 'size:5'];
            $rules["winners.all_pba.{$key}.*"] = ['required', 'integer', 'distinct', 'exists:players,id'];
        }

        $data = $request->validate($rules);
        $seasonId = (int) $data['season_id'];
        $winners = $data['winners'];
        $allPbaPlayerIds = collect(self::ALL_PBA_TEAMS)
            ->flatMap(fn ($name, $key) => $winners['all_pba'][$key])
            ->map(fn ($id) => (int) $id);

        if ($allPbaPlayerIds->unique()->count() !== $allPbaPlayerIds->count()) {
            throw ValidationException::withMessages([
                'winners.all_pba' => ['A player can only be selected for one All-PBA team.'],
            ]);
        }

        $selectedPlayerIds = collect(self::PLAYER_AWARDS)
            ->keys()
            ->map(fn ($key) => $winners[$key] ?? null)
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->merge($allPbaPlayerIds)
            ->unique();
        $rosteredPlayerIds = TeamRoster::query()
            ->where('season_id', $seasonId)
            ->whereIn('player_id', $selectedPlayerIds)
            ->pluck('player_id')
            ->map(fn ($id) => (int) $id)
            ->unique();

        if ($rosteredPlayerIds->count() !== $selectedPlayerIds->count()) {
            throw ValidationException::withMessages([
                'winners' => ['Every selected player must be on a team roster for this season.'],
            ]);
        }

        $coachId = $winners['coach_of_the_year'] ?? null;
        if ($coachId && ! TeamCoach::query()
            ->where('season_id', $seasonId)
            ->where('coach_id', $coachId)
            ->exists()) {
            throw ValidationException::withMessages([
                'winners.coach_of_the_year' => ['The selected coach must be assigned to a team for this season.'],
            ]);
        }

        $awardNames = array_merge(
            array_values(self::PLAYER_AWARDS),
            ['Coach of the Year'],
            array_values(self::ALL_PBA_TEAMS),
        );

        DB::transaction(function () use ($seasonId, $winners, $awardNames) {
            Award::query()
                ->where('season_id', $seasonId)
                ->whereIn('name', $awardNames)
                ->delete();

            foreach (self::PLAYER_AWARDS as $key => $name) {
                $playerId = $winners[$key] ?? null;
                if ($playerId) {
                    $this->createAward($seasonId, $name, 'player_id', (int) $playerId);
                }
            }

            $coachId = $winners['coach_of_the_year'] ?? null;
            if ($coachId) {
                $this->createAward($seasonId, 'Coach of the Year', 'coach_id', (int) $coachId);
            }

            foreach (self::ALL_PBA_TEAMS as $key => $name) {
                foreach ($winners['all_pba'][$key] as $playerId) {
                    $this->createAward($seasonId, $name, 'player_id', (int) $playerId);
                }
            }
        });

        return response()->json(['message' => 'Season awards saved']);
    }

    private function createAward(int $seasonId, string $name, string $recipientColumn, int $recipientId): void
    {
        $teamId = $recipientColumn === 'player_id'
            ? TeamRoster::query()
                ->where('season_id', $seasonId)
                ->where('player_id', $recipientId)
                ->value('team_id')
            : TeamCoach::query()
                ->where('season_id', $seasonId)
                ->where('coach_id', $recipientId)
                ->value('team_id');

        Award::query()->create([
            'season_id' => $seasonId,
            'name' => $name,
            $recipientColumn => $recipientId,
            'team_id' => $teamId,
        ]);
    }
}
