<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Conference;
use App\Models\Division;
use App\Models\Season;
use App\Models\Team;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TeamController extends Controller
{
    public function seasons(): JsonResponse
    {
        $seasons = Season::query()->orderByDesc('id')->get();

        return response()->json($seasons);
    }

    public function divisions(): JsonResponse
    {
        return response()->json(Division::query()->orderBy('name')->get());
    }

    public function conferences(): JsonResponse
    {
        return response()->json(
            Conference::query()->orderBy('name')->get(['id', 'name', 'start_date', 'end_date'])
        );
    }

    public function index(): JsonResponse
    {
        $teams = Team::query()
            ->orderBy('name')
            ->get();
        $relationErrors = [];

        foreach (['division', 'owner', 'venue'] as $relation) {
            try {
                $teams->load($relation);
            } catch (QueryException) {
                $teams->each(fn (Team $team) => $team->setRelation($relation, null));
                $relationErrors[$relation] = 'Unable to load team '.$relation.' data.';
            }
        }

        $data = $teams->map(fn (Team $t) => [
            'id' => $t->id,
            'name' => $t->name,
            'abbreviation' => $t->abbreviation,
            'city' => $t->city,
            'division_id' => $t->division_id,
            'division_name' => $t->division?->name,
            'venue_id' => $t->venue_id,
            'primary_color' => $t->primary_color,
            'secondary_color' => $t->secondary_color,
            'logo_url' => $t->logo_url,
            'status' => $t->status,
            'owner_name' => $t->owner?->owner_name,
            'company' => $t->owner?->company,
            'arena' => $t->venue?->homecourt,
            'capacity' => $t->venue?->capacity,
        ]);

        if ($relationErrors !== []) {
            return response()->json([
                'data' => $data,
                'errors' => $relationErrors,
            ]);
        }

        return response()->json($data);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'abbreviation' => ['nullable', 'string', 'max:10'],
            'city' => ['nullable', 'string', 'max:255'],
            'division_id' => ['nullable', 'exists:divisions,id'],
            'primary_color' => ['nullable', 'string', 'max:20'],
            'secondary_color' => ['nullable', 'string', 'max:20'],
            'venue_id' => ['nullable', 'exists:venues,id'],
        ]);

        $team = Team::query()->create($data);
        $team->load('division');

        return response()->json($team, 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'abbreviation' => ['nullable', 'string', 'max:10'],
            'city' => ['nullable', 'string', 'max:255'],
            'division_id' => ['nullable', 'integer', 'exists:divisions,id'],
            'owner_name' => ['nullable', 'string', 'max:255', 'required_with:company'],
            'company' => ['nullable', 'string', 'max:255'],
            'arena' => ['nullable', 'string', 'max:255'],
            'capacity' => ['nullable', 'integer', 'min:0', 'max:100000'],
        ]);

        $team = \Illuminate\Support\Facades\DB::transaction(function () use ($id, $data) {
            $team = Team::query()->lockForUpdate()->findOrFail($id);
            $team->update([
                'name' => $data['name'],
                'abbreviation' => $data['abbreviation'] ?? null,
                'city' => $data['city'] ?? null,
                'division_id' => $data['division_id'] ?? null,
            ]);

            if (! empty($data['owner_name']) || ! empty($data['company'])) {
                $team->owner()->updateOrCreate([], [
                    'owner_name' => $data['owner_name'],
                    'company' => $data['company'] ?? null,
                ]);
            } else {
                $team->owner()->delete();
            }

            $venue = $team->venue;
            if (! empty($data['arena']) || array_key_exists('capacity', $data)) {
                $venue ??= new \App\Models\Venue();
                $venue->homecourt = $data['arena'] ?? null;
                $venue->city = $data['city'] ?? null;
                $venue->capacity = $data['capacity'] ?? null;
                $venue->team_id = $team->id;
                $venue->save();
                $team->venue()->associate($venue);
                $team->save();
            }

            return $team->fresh(['division', 'owner', 'venue']);
        });

        return response()->json([
            'message' => 'Team information updated.',
            'team' => [
                'id' => $team->id,
                'name' => $team->name,
                'abbreviation' => $team->abbreviation,
                'city' => $team->city,
                'division_id' => $team->division_id,
                'division_name' => $team->division?->name,
                'owner_name' => $team->owner?->owner_name,
                'company' => $team->owner?->company,
                'arena' => $team->venue?->homecourt,
                'capacity' => $team->venue?->capacity,
                'venue_id' => $team->venue_id,
            ],
        ]);
    }
}