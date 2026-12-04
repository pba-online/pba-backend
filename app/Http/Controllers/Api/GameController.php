<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Game;
use App\Models\Season;
use App\Models\Team;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class GameController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $seasonId = $request->integer('season_id') ?: Season::current()?->id;
        $teamId = $request->integer('team_id') ?: null;
        $games = Game::query()
            ->with(['homeTeam', 'awayTeam', 'venue'])
            ->when($seasonId, fn ($query) => $query->where('season_id', $seasonId))
            ->when($teamId, fn ($query) => $query->where(function ($inner) use ($teamId) {
                $inner->where('home_team_id', $teamId)->orWhere('away_team_id', $teamId);
            }))
            ->when($request->query('start_date'), fn ($query, $date) => $query->whereDate('game_date', '>=', $date))
            ->when($request->query('end_date'), fn ($query, $date) => $query->whereDate('game_date', '<=', $date))
            ->orderBy('game_date')
            ->get()
            ->map(fn (Game $game) => $this->formatGame($game));

        return response()->json($games);
    }

    public function previewSchedule(Request $request): JsonResponse
    {
        $data = $request->validate([
            'start_date' => ['required', 'date_format:Y-m-d'],
            'end_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:start_date'],
            'days' => ['required', 'array', 'min:1'],
            'days.*.weekday' => ['required', 'integer', 'between:0,6', 'distinct'],
            'days.*.games_per_day' => ['required', 'integer', 'min:1'],
            'days.*.times' => ['required', 'array', 'min:1'],
            'days.*.times.*' => ['required', 'date_format:H:i'],
            'no_game_dates' => ['sometimes', 'array'],
            'no_game_dates.*' => ['required', 'date_format:Y-m-d', 'distinct'],
        ]);
        $season = Season::current()?->load('conference');
        abort_unless($season, 422, 'Select a current season before generating a schedule.');
        [$seasonStart, $seasonEnd] = $this->seasonDateBounds($season);
        if (($seasonStart && $data['start_date'] < $seasonStart) ||
            ($seasonEnd && $data['end_date'] > $seasonEnd)) {
            abort(422, 'The schedule dates must be within the current season conference dates.');
        }

        $teams = Team::query()->with('venue')->orderBy('id')->get();
        $teamCount = $teams->count();
        if ($teamCount < 2) {
            abort(422, 'At least two teams are required to generate a schedule.');
        }
        if (Game::query()->where('season_id', $season->id)->exists()) {
            abort(409, 'Games already exist for the current season. Edit or remove them before generating a new schedule.');
        }

        $daySettings = collect($data['days'])->keyBy('weekday');
        $noGameDates = array_fill_keys($data['no_game_dates'] ?? [], true);
        foreach (array_keys($noGameDates) as $noGameDate) {
            if ($noGameDate < $data['start_date'] || $noGameDate > $data['end_date']) {
                abort(422, 'No-game dates must be within the selected schedule date range.');
            }
        }
        $maxGamesPerDay = intdiv($teamCount, 2);
        foreach ($daySettings as $settings) {
            if ($settings['games_per_day'] > $maxGamesPerDay) {
                abort(422, 'A team can only play once per day; the maximum is '.$maxGamesPerDay.' games.');
            }
        }

        $teamsById = $teams->keyBy('id');
        $rounds = $this->doubleRoundRobinRounds($teams->pluck('id')->map(fn ($id) => (int) $id)->all());
        $dates = [];
        $gameSlots = 0;
        $date = Carbon::parse($data['start_date'])->startOfDay();
        $endDate = Carbon::parse($data['end_date'])->startOfDay();

        while ($date->lte($endDate)) {
            $settings = $daySettings->get($date->dayOfWeek);
            $dateKey = $date->toDateString();
            if ($settings && ! isset($noGameDates[$dateKey])) {
                $dates[] = [
                    'date' => $date->copy(),
                    'settings' => $settings,
                ];
                $gameSlots += $settings['games_per_day'];
            }
            $date->addDay();
        }

        $expectedGames = $teamCount * ($teamCount - 1);
        if ($expectedGames > 1500 || $gameSlots > 1500) {
            abort(422, 'Generated schedules cannot exceed 1500 games.');
        }
        if ($gameSlots !== $expectedGames) {
            abort(422, 'A double round-robin schedule requires '.$expectedGames.' games, but the selected dates and daily settings provide '.$gameSlots.' game slots.');
        }

        $homeCounts = array_fill_keys($teams->pluck('id')->map(fn ($id) => (int) $id)->all(), 0);
        $awayCounts = $homeCounts;
        $lastSides = [];
        $streaks = [];
        $pairCounts = [];
        $preview = [];

        foreach ($dates as $dateIndex => $dateEntry) {
            $usedTeams = [];
            $settings = $dateEntry['settings'];

            for ($gameIndex = 0; $gameIndex < $settings['games_per_day']; $gameIndex++) {
                $bestRoundIndex = null;
                $bestFixtureIndex = null;

                foreach ($rounds as $roundIndex => $roundFixtures) {
                    $bestScore = PHP_INT_MAX;
                    foreach ($roundFixtures as $fixtureIndex => $fixture) {
                        $homeId = $fixture['home_team_id'];
                        $awayId = $fixture['away_team_id'];
                        if (isset($usedTeams[$homeId]) || isset($usedTeams[$awayId])) {
                            continue;
                        }

                        $candidatePairKey = min($homeId, $awayId).':'.max($homeId, $awayId);
                        $score = ($pairCounts[$candidatePairKey] ?? 0) * 10000;
                        foreach ([[$homeId, 'home'], [$awayId, 'away']] as [$teamId, $side]) {
                            if (($lastSides[$teamId] ?? null) === $side) {
                                $score += 1000 + (($streaks[$teamId] ?? 0) * 100);
                            }
                        }
                        $score += abs(($homeCounts[$homeId] + 1) - $awayCounts[$homeId]) * 10;
                        $score += abs($homeCounts[$awayId] - ($awayCounts[$awayId] + 1)) * 10;
                        $score += ($fixtureIndex + $dateIndex + $gameIndex) % 17;

                        if ($score < $bestScore) {
                            $bestFixtureIndex = $fixtureIndex;
                            $bestScore = $score;
                        }
                    }
                    if ($bestFixtureIndex !== null) {
                        $bestRoundIndex = $roundIndex;
                        break;
                    }
                }

                if ($bestRoundIndex === null || $bestFixtureIndex === null) {
                    abort(422, 'The selected daily game counts cannot be arranged without scheduling a team twice on one day. Adjust the setup and regenerate.');
                }

                $fixture = $rounds[$bestRoundIndex][$bestFixtureIndex];
                unset($rounds[$bestRoundIndex][$bestFixtureIndex]);
                $homeId = $fixture['home_team_id'];
                $awayId = $fixture['away_team_id'];
                $pairKey = min($homeId, $awayId).':'.max($homeId, $awayId);
                $home = $teamsById[$homeId];
                $time = $settings['times'][$gameIndex % count($settings['times'])];
                $preview[] = [
                    'season_id' => $season->id,
                    'home_team_id' => $homeId,
                    'away_team_id' => $awayId,
                    'venue_id' => $home->venue_id,
                    'game_date' => $dateEntry['date']->format('Y-m-d').' '.$time.':00',
                    'home_team' => ['id' => $homeId, 'name' => $home->name],
                    'away_team' => ['id' => $awayId, 'name' => $teamsById[$awayId]->name],
                    'venue_name' => $home->venue?->homecourt,
                ];
                $usedTeams[$homeId] = true;
                $usedTeams[$awayId] = true;
                $pairCounts[$pairKey] = ($pairCounts[$pairKey] ?? 0) + 1;
                $homeCounts[$homeId]++;
                $awayCounts[$awayId]++;
                foreach ([[$homeId, 'home'], [$awayId, 'away']] as [$teamId, $side]) {
                    $streaks[$teamId] = ($lastSides[$teamId] ?? null) === $side
                        ? ($streaks[$teamId] ?? 0) + 1
                        : 1;
                    $lastSides[$teamId] = $side;
                }
            }
        }

        return response()->json([
            'season_id' => $season->id,
            'expected_games' => $expectedGames,
            'games_per_team' => 2 * ($teamCount - 1),
            'games' => array_values($preview),
        ]);
    }

    public function confirmSchedule(Request $request): JsonResponse
    {
        $data = $request->validate([
            'season_id' => ['required', 'integer', 'exists:seasons,id'],
            'games' => ['required', 'array', 'min:1', 'max:1500'],
            'games.*.home_team_id' => ['required', 'integer', 'exists:teams,id'],
            'games.*.away_team_id' => ['required', 'integer', 'exists:teams,id'],
            'games.*.venue_id' => ['nullable', 'integer', 'exists:venues,id'],
            'games.*.game_date' => ['required', 'date_format:Y-m-d H:i:s'],
        ]);

        $dateTeamIds = [];
        $season = Season::query()->with('conference')->findOrFail($data['season_id']);
        [$seasonStart, $seasonEnd] = $this->seasonDateBounds($season);
        foreach ($data['games'] as $game) {
            if ((int) $game['home_team_id'] === (int) $game['away_team_id']) {
                abort(422, 'A team cannot play itself.');
            }
            $date = substr($game['game_date'], 0, 10);
            if (($seasonStart && $date < $seasonStart) || ($seasonEnd && $date > $seasonEnd)) {
                abort(422, 'Every game must be scheduled within the season conference dates.');
            }
            foreach ([$game['home_team_id'], $game['away_team_id']] as $teamId) {
                $key = $date.':'.$teamId;
                if (isset($dateTeamIds[$key])) {
                    abort(422, 'A team cannot play more than once on the same day.');
                }
                $dateTeamIds[$key] = true;
            }
        }

        $teamIds = Team::query()->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
        $expectedGames = count($teamIds) * (count($teamIds) - 1);
        if (count($data['games']) !== $expectedGames) {
            abort(422, 'The confirmed schedule must contain every home-and-away matchup exactly once.');
        }
        $directedMatchups = [];
        foreach ($data['games'] as $game) {
            $key = (int) $game['home_team_id'].':'.(int) $game['away_team_id'];
            if (isset($directedMatchups[$key])) {
                abort(422, 'A home-and-away matchup can only appear once.');
            }
            $directedMatchups[$key] = true;
        }
        if (count($directedMatchups) !== $expectedGames) {
            abort(422, 'The confirmed schedule must contain every home-and-away matchup exactly once.');
        }
        if (Game::query()->where('season_id', $data['season_id'])->exists()) {
            abort(409, 'Games already exist for this season. Remove them before confirming a new schedule.');
        }

        $conflict = Game::query()
            ->where('season_id', $data['season_id'])
            ->where('status', 'scheduled')
            ->where(function (Builder $query) use ($dateTeamIds) {
                foreach (array_keys($dateTeamIds) as $key) {
                    [$date, $teamId] = explode(':', $key, 2);
                    $query->orWhere(function (Builder $slot) use ($date, $teamId) {
                        $slot->whereDate('game_date', $date)
                            ->where(function (Builder $teams) use ($teamId) {
                                $teams->where('home_team_id', $teamId)->orWhere('away_team_id', $teamId);
                            });
                    });
                }
            })
            ->exists();
        if ($conflict) {
            abort(409, 'One or more teams already have a scheduled game on the selected date.');
        }

        $teamsById = Team::query()->with('venue')->get()->keyBy('id');
        $games = DB::transaction(fn () => collect($data['games'])->map(function ($game) use ($data, $teamsById) {
            $homeTeam = $teamsById[$game['home_team_id']];
            $model = Game::query()->create([
                ...$game,
                'season_id' => $data['season_id'],
                'venue_id' => $homeTeam->venue_id,
                'status' => 'scheduled',
            ]);

            return $this->formatGame($model->load(['homeTeam', 'awayTeam', 'venue']));
        })->values());

        return response()->json(['message' => 'Schedule confirmed.', 'games' => $games], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'home_team_id' => ['required', 'integer', 'exists:teams,id'],
            'away_team_id' => ['required', 'integer', 'different:home_team_id', 'exists:teams,id'],
            'game_date' => ['required', 'date_format:Y-m-d H:i:s'],
        ]);

        $game = DB::transaction(function () use ($id, $data) {
            $game = Game::query()->lockForUpdate()->findOrFail($id);
            if ($game->status !== 'scheduled') {
                abort(409, 'Only scheduled games can be edited.');
            }

            $date = substr($data['game_date'], 0, 10);
            [$seasonStart, $seasonEnd] = $this->seasonDateBounds($game->season()->with('conference')->firstOrFail());
            if (($seasonStart && $date < $seasonStart) || ($seasonEnd && $date > $seasonEnd)) {
                abort(422, 'The game date must be within the season conference dates.');
            }
            $teamConflict = Game::query()
                ->where('season_id', $game->season_id)
                ->where('status', 'scheduled')
                ->where('id', '!=', $game->id)
                ->whereDate('game_date', $date)
                ->where(function (Builder $query) use ($data) {
                    $query->whereIn('home_team_id', [$data['home_team_id'], $data['away_team_id']])
                        ->orWhereIn('away_team_id', [$data['home_team_id'], $data['away_team_id']]);
                })
                ->exists();
            if ($teamConflict) {
                abort(422, 'A team already has a game scheduled on that date.');
            }

            $homeTeam = Team::query()->with('venue')->findOrFail($data['home_team_id']);
            $game->update([
                'home_team_id' => $data['home_team_id'],
                'away_team_id' => $data['away_team_id'],
                'game_date' => $data['game_date'],
                'venue_id' => $homeTeam->venue_id,
            ]);

            return $game->fresh()->load(['homeTeam', 'awayTeam', 'venue']);
        });

        return response()->json([
            'message' => 'Game updated.',
            'game' => $this->formatGame($game),
        ]);
    }

    public function destroy(int $id): JsonResponse
    {
        $game = Game::query()->findOrFail($id);
        if ($game->status !== 'scheduled') {
            abort(409, 'Only scheduled games can be deleted.');
        }

        $game->delete();

        return response()->json(['message' => 'Game deleted.']);
    }

    private function doubleRoundRobinRounds(array $teamIds): array
    {
        $rotation = $teamIds;
        if (count($rotation) % 2 !== 0) {
            $rotation[] = null;
        }

        $firstLegRounds = [];
        $roundCount = count($rotation) - 1;
        $gamesPerRound = intdiv(count($rotation), 2);

        for ($round = 0; $round < $roundCount; $round++) {
            $roundFixtures = [];
            for ($pair = 0; $pair < $gamesPerRound; $pair++) {
                $first = $rotation[$pair];
                $second = $rotation[count($rotation) - 1 - $pair];
                if ($first === null || $second === null) {
                    continue;
                }
                if (($round + $pair) % 2 !== 0) {
                    [$first, $second] = [$second, $first];
                }
                $roundFixtures[] = [
                    'home_team_id' => $first,
                    'away_team_id' => $second,
                ];
            }
            $firstLegRounds[] = $roundFixtures;

            $fixed = $rotation[0];
            $rotating = array_slice($rotation, 1);
            array_unshift($rotating, array_pop($rotating));
            $rotation = [$fixed, ...$rotating];
        }

        $returnLegRounds = array_map(
            fn (array $round) => array_map(fn (array $fixture) => [
                'home_team_id' => $fixture['away_team_id'],
                'away_team_id' => $fixture['home_team_id'],
            ], $round),
            array_reverse($firstLegRounds)
        );

        return array_merge($firstLegRounds, $returnLegRounds);
    }

    private function seasonDateBounds(Season $season): array
    {
        $start = $season->conference?->start_date;
        $end = $season->conference?->end_date;
        preg_match_all('/\d{4}/', (string) $season->season_year, $years);
        $yearStart = null;
        $yearEnd = null;
        if (count($years[0]) >= 2) {
            $yearStart = $years[0][0].'-01-01';
            $yearEnd = $years[0][1].'-12-31';
        } elseif (count($years[0]) === 1) {
            $yearStart = $years[0][0].'-01-01';
            $yearEnd = $years[0][0].'-12-31';
        }

        return [
            $start ? substr((string) $start, 0, 10) : $yearStart,
            $end ? substr((string) $end, 0, 10) : $yearEnd,
        ];
    }

    private function formatGame(Game $game): array
    {
        return [
            'id' => $game->id,
            'season_id' => $game->season_id,
            'home_team_id' => $game->home_team_id,
            'away_team_id' => $game->away_team_id,
            'date' => $game->game_date?->toDateString(),
            'game_date' => $game->game_date?->toDateTimeString(),
            'game_time' => $game->game_date?->format('H:i'),
            'home_score' => $game->home_score,
            'away_score' => $game->away_score,
            'status' => $game->status,
            'result' => $game->home_score !== null
                ? "{$game->home_score}–{$game->away_score}"
                : null,
            'home_team' => $game->homeTeam ? ['id' => $game->homeTeam->id, 'name' => $game->homeTeam->name] : null,
            'away_team' => $game->awayTeam ? ['id' => $game->awayTeam->id, 'name' => $game->awayTeam->name] : null,
            'home_team_name' => $game->homeTeam?->name,
            'away_team_name' => $game->awayTeam?->name,
            'venue' => $game->venue ? ['id' => $game->venue->id, 'name' => $game->venue->homecourt] : null,
            'venue_name' => $game->venue?->homecourt,
        ];
    }
}
