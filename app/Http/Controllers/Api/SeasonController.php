<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Conference;
use App\Models\Season;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SeasonController extends Controller
{
    /**
     * Get seasons for the Season Filter.
     */
    public function seasons(): JsonResponse
    {
        $seasons = Season::query()
            ->with('conference:id,name,start_date,end_date')
            ->orderByDesc('season_year')
            ->orderByDesc('id')
            ->get([
                'id',
                'season_year',
                'conference_season',
                'conference_id',
                'is_current',
            ]);

        return response()->json($seasons);
    }

    /**
     * Create a new season.
     */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'season_year' => ['required', 'string', 'max:20'],
            'conference_season' => ['required', 'string', 'max:255'],
            'conference_id' => [
                'required',
                'integer',
                'exists:conference,id'
            ],
            'is_current' => ['boolean'],
            'start_date' => ['nullable', 'required_with:end_date', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'required_with:start_date', 'date_format:Y-m-d', 'after_or_equal:start_date'],
        ]);

        $season = DB::transaction(function () use ($data) {
            if (! empty($data['is_current'])) {
                Season::query()->update(['is_current' => false]);
            }

            Conference::query()->whereKey($data['conference_id'])->update([
                'start_date' => $data['start_date'] ?? null,
                'end_date' => $data['end_date'] ?? null,
            ]);

            $season = Season::query()->create([
                'season_year' => $data['season_year'],
                'conference_season' => $data['conference_season'],
                'conference_id' => $data['conference_id'],
                'is_current' => $data['is_current'] ?? false,
            ]);

            return $season->load('conference:id,name,start_date,end_date');
        });

        return response()->json($season, 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'season_year' => ['required', 'string', 'max:20'],
            'conference_season' => ['required', 'string', 'max:255'],
            'conference_id' => ['required', 'integer', 'exists:conference,id'],
            'start_date' => ['nullable', 'required_with:end_date', 'date_format:Y-m-d'],
            'end_date' => ['nullable', 'required_with:start_date', 'date_format:Y-m-d', 'after_or_equal:start_date'],
        ]);

        $season = DB::transaction(function () use ($data, $id) {
            $season = Season::query()->lockForUpdate()->findOrFail($id);
            $season->update([
                'season_year' => $data['season_year'],
                'conference_season' => $data['conference_season'],
                'conference_id' => $data['conference_id'],
            ]);

            Conference::query()->whereKey($data['conference_id'])->update([
                'start_date' => $data['start_date'] ?? null,
                'end_date' => $data['end_date'] ?? null,
            ]);

            return $season->fresh()->load('conference:id,name,start_date,end_date');
        });

        return response()->json(['message' => 'Season updated.', 'season' => $season]);
    }

    public function setCurrent(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'is_current' => ['required', 'boolean'],
        ]);
        $season = Season::query()->findOrFail($id);

        DB::transaction(function () use ($season, $data) {
            if ($data['is_current']) {
                Season::query()->where('id', '!=', $season->id)->update(['is_current' => false]);
            }

            $season->update(['is_current' => $data['is_current']]);
        });

        return response()->json([
            'message' => $data['is_current'] ? 'Current season updated' : 'Current season cleared',
            'season' => $season->fresh(),
        ]);
    }
}