<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;

class ContractController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $type = $request->input('type', 'player');
        $teamId = $request->integer('team_id') ?: null;

        if (! in_array($type, ['player', 'coach'], true)) {
            return response()->json(['message' => 'Invalid contract type.'], 422);
        }

        $query = DB::table('contracts as c')
            ->leftJoin('teams as t', 't.id', '=', 'c.team_id');

        $hasPlayerJoin = Schema::hasTable('players') && Schema::hasColumn('contracts', 'player_id');
        $hasCoachJoin = Schema::hasTable('coaches') && Schema::hasColumn('contracts', 'coach_id');
        $hasStartSeasonJoin = Schema::hasTable('seasons') && Schema::hasColumn('contracts', 'start_season_id');
        $hasEndSeasonJoin = Schema::hasTable('seasons') && Schema::hasColumn('contracts', 'end_season_id');

        if ($hasPlayerJoin) {
            $query->leftJoin('players as p', 'p.id', '=', 'c.player_id');
        }
        if ($hasCoachJoin) {
            $query->leftJoin('coaches as coach', 'coach.id', '=', 'c.coach_id');
        }
        if ($hasStartSeasonJoin) {
            $query->leftJoin('seasons as start_season', 'start_season.id', '=', 'c.start_season_id');
        }
        if ($hasEndSeasonJoin) {
            $query->leftJoin('seasons as end_season', 'end_season.id', '=', 'c.end_season_id');
        }

        $query
            ->when(Schema::hasColumn('contracts', 'is_active'), fn ($q) => $q->where('c.is_active', true))
            ->when(! Schema::hasColumn('contracts', 'is_active') && Schema::hasColumn('contracts', 'status'), fn ($q) => $q->where('c.status', 'active'))
            ->when(Schema::hasColumn('contracts', 'type'), fn ($q) => $q->where('c.type', $type))
            ->when(Schema::hasColumn('contracts', $type.'_id'), fn ($q) => $q->whereNotNull('c.'.$type.'_id'))
            ->when(Schema::hasColumn('contracts', $type === 'player' ? 'coach_id' : 'player_id'), fn ($q) => $q->whereNull('c.'.($type === 'player' ? 'coach_id' : 'player_id')))
            ->when($teamId, fn ($q) => $q->where('c.team_id', $teamId))
            ->orderBy('c.team_id')
            ->orderBy('c.id');

        $columns = ['c.id', 'c.team_id', 'c.total_salary', 't.name as team_name'];
        foreach (['player_id', 'coach_id', 'start_season_id', 'end_season_id'] as $column) {
            if (Schema::hasColumn('contracts', $column)) {
                $columns[] = 'c.'.$column;
            }
        }
        if (Schema::hasColumn('contracts', 'type')) {
            $columns[] = 'c.type as contract_kind';
        } elseif (Schema::hasColumn('contracts', 'contract_type')) {
            $columns[] = 'c.contract_type as contract_kind';
        }
        foreach ([
            'p.first_name as player_first_name',
            'p.last_name as player_last_name',
            'coach.name as coach_name',
            'coach.first_name as coach_first_name',
            'coach.last_name as coach_last_name',
            'start_season.season_year as start_season_year',
            'end_season.season_year as end_season_year',
        ] as $column) {
            [$table, $field] = explode('.', $column, 2);
            $table = explode(' ', $table)[0];
            $source = explode(' as ', $field)[0];
            if (($table === 'p' && $hasPlayerJoin && Schema::hasColumn('players', $source))
                || ($table === 'coach' && $hasCoachJoin && Schema::hasColumn('coaches', $source))
                || ($table === 'start_season' && $hasStartSeasonJoin && Schema::hasColumn('seasons', $source))
                || ($table === 'end_season' && $hasEndSeasonJoin && Schema::hasColumn('seasons', $source))) {
                $columns[] = $column;
            }
        }

        $contracts = $query->get($columns);

        $yearRows = Schema::hasTable('contract_years')
            ? DB::table('contract_years')->whereIn('contract_id', $contracts->pluck('id'))->get()->groupBy('contract_id')
            : collect();
        $seasonLabelColumn = collect(['season_year', 'year', 'name'])
            ->first(fn ($column) => Schema::hasTable('seasons') && Schema::hasColumn('seasons', $column));
        $seasonLabels = $seasonLabelColumn
            ? DB::table('seasons')->pluck($seasonLabelColumn, 'id')
            : collect();

        $data = $contracts->map(function ($contract) use ($yearRows, $seasonLabels, $type) {
            $salaryYears = collect();
            $startSeasonLabel = $contract->start_season_year
                ?? (($contract->start_season_id ?? null) && isset($seasonLabels[$contract->start_season_id])
                    ? $seasonLabels[$contract->start_season_id]
                    : null);
            foreach ($yearRows->get($contract->id, collect()) as $rowIndex => $row) {
                if (Schema::hasColumn('contract_years', 'season_id')) {
                    $yearNumber = $row->year_number ?? ($rowIndex + 1);
                    $salary = $row->salary ?? null;
                    if ($salary !== null) {
                        $seasonId = $row->season_id ?? null;
                        $label = $seasonId && isset($seasonLabels[$seasonId])
                            ? $seasonLabels[$seasonId]
                            : $this->seasonLabel($startSeasonLabel, (int) $yearNumber);
                        $salaryYears->push([
                            'year' => $label,
                            'season' => $label,
                            'season_year' => $label,
                            'season_id' => $seasonId,
                            'salary' => $salary,
                            'amount' => $salary,
                            'year_number' => (int) $yearNumber,
                            'player_option' => (bool) ($row->player_option ?? false),
                            'team_option' => (bool) ($row->team_option ?? false),
                        ]);
                    }

                    continue;
                }

                for ($yearNumber = 1; $yearNumber <= 5; $yearNumber++) {
                    $column = 'year_'.$yearNumber;
                    $salary = Schema::hasColumn('contract_years', $column) ? $row->{$column} : null;
                    if ($salary === null && $yearNumber === 1) {
                        $salary = $row->salary ?? null;
                    }
                    if ($salary === null) {
                        continue;
                    }
                    $seasonLabel = $this->seasonLabel($startSeasonLabel, $yearNumber);
                    $salaryYears->push([
                        'year' => $seasonLabel,
                        'season' => $seasonLabel,
                        'season_year' => $seasonLabel,
                        'season_id' => null,
                        'salary' => $salary,
                        'amount' => $salary,
                        'year_number' => $yearNumber,
                        'player_option' => (bool) ($row->player_option ?? false),
                        'team_option' => (bool) ($row->team_option ?? false),
                    ]);
                }
            }

            $name = $type === 'coach'
                ? (trim(($contract->coach_first_name ?? '').' '.($contract->coach_last_name ?? '')) ?: ($contract->coach_name ?? ''))
                : trim(($contract->player_first_name ?? '').' '.($contract->player_last_name ?? ''));
            $personId = $contract->{$type.'_id'} ?? null;
            $person = $name === '' ? null : [
                'id' => $personId,
                'name' => $name,
                'first_name' => $type === 'player' ? ($contract->player_first_name ?? null) : ($contract->coach_first_name ?? null),
                'last_name' => $type === 'player' ? ($contract->player_last_name ?? null) : ($contract->coach_last_name ?? null),
            ];

            return [
                'id' => $contract->id,
                'team_id' => $contract->team_id,
                'team' => $contract->team_id ? ['id' => $contract->team_id, 'name' => $contract->team_name] : null,
                'team_name' => $contract->team_name,
                'type' => $type,
                'contract_type' => $contract->contract_kind ?? $type,
                'status' => 'active',
                'player' => $type === 'player' ? $person : null,
                'coach' => $type === 'coach' ? $person : null,
                'name' => $name ?: '—',
                'person_name' => $name ?: '—',
                'start_season_id' => $contract->start_season_id ?? null,
                'end_season_id' => $contract->end_season_id ?? null,
                'start_season_year' => $contract->start_season_year ?? null,
                'end_season_year' => $contract->end_season_year ?? null,
                'years_count' => $salaryYears->count(),
                'years' => $salaryYears->values(),
                'contract_years' => $salaryYears->values(),
                'total_salary' => $contract->total_salary,
                'total' => $contract->total_salary,
                'full_contract_salary' => $contract->total_salary,
            ];
        });

        return response()->json($data->values());
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'years' => ['required', 'array', 'min:1', 'max:5'],
            'years.*.year_number' => ['required', 'integer', 'min:1', 'max:5', 'distinct'],
            'years.*.salary' => ['required', 'integer', 'min:0', 'max:2000000000'],
        ]);
        $user = $request->user();
        abort_unless(in_array($user->role, ['admin', 'team'], true), 403, 'Forbidden');
        $teamId = $user->role === 'team' ? $user->team_id : null;
        if ($user->role === 'team') {
            abort_unless($teamId, 403, 'This account is not assigned to a team.');
        }
        $totalSalary = collect($data['years'])->sum('salary');

        DB::transaction(function () use ($id, $data, $teamId, $totalSalary) {
            $contractQuery = DB::table('contracts')->where('id', $id);
            if ($teamId) {
                $contractQuery->where('team_id', $teamId);
            }
            $contract = $contractQuery->lockForUpdate()->first();
            abort_unless($contract !== null, 404, 'Contract not found.');
            if ((Schema::hasColumn('contracts', 'is_active') && ! $contract->is_active)
                || (Schema::hasColumn('contracts', 'status') && $contract->status !== 'active')) {
                abort(404, 'Contract not found.');
            }
            $years = collect($data['years'])->keyBy('year_number');
            $rows = DB::table('contract_years')->where('contract_id', $contract->id)->get();
            $availableYears = Schema::hasColumn('contract_years', 'season_id')
                ? $rows->map(fn ($row, $index) => (int) ($row->year_number ?? ($index + 1)))
                : collect(range(1, 5))->filter(function ($yearNumber) use ($rows) {
                    $row = $rows->first();

                    return $row && (
                        (Schema::hasColumn('contract_years', 'year_'.$yearNumber) && $row->{'year_'.$yearNumber} !== null)
                        || ($yearNumber === 1 && Schema::hasColumn('contract_years', 'salary'))
                    );
                });
            $requestedYears = collect($data['years'])
                ->pluck('year_number')
                ->map(fn ($yearNumber) => (int) $yearNumber)
                ->sort()
                ->values();
            if ($requestedYears->all() !== $availableYears->sort()->values()->all()) {
                throw ValidationException::withMessages([
                    'years' => ['The submitted salary years do not match this contract.'],
                ]);
            }

            if (Schema::hasColumn('contract_years', 'season_id')) {
                foreach ($rows as $rowIndex => $row) {
                    $yearNumber = (int) ($row->year_number ?? ($rowIndex + 1));
                    if (isset($years[$yearNumber])) {
                        $updates = ['salary' => $years[$yearNumber]['salary']];
                        if (Schema::hasColumn('contract_years', 'updated_at')) {
                            $updates['updated_at'] = now();
                        }
                        DB::table('contract_years')->where('id', $row->id)->update($updates);
                    }
                }
            } else {
                $row = $rows->first();
                abort_unless($row, 422, 'This contract has no salary years to edit.');
                $updates = [];
                foreach ($years as $yearNumber => $year) {
                    $column = 'year_'.$yearNumber;
                    if (Schema::hasColumn('contract_years', $column)) {
                        $updates[$column] = $year['salary'];
                    }
                }
                if (Schema::hasColumn('contract_years', 'salary') && isset($years[1])) {
                    $updates['salary'] = $years[1]['salary'];
                }
                if ($updates) {
                    DB::table('contract_years')->where('id', $row->id)->update($updates);
                }
            }

            $updates = ['total_salary' => $totalSalary];
            if (Schema::hasColumn('contracts', 'updated_at')) {
                $updates['updated_at'] = now();
            }
            DB::table('contracts')->where('id', $contract->id)->update($updates);
        });

        return response()->json([
            'message' => 'Contract updated.',
            'contract' => [
                'id' => $id,
                'total_salary' => $totalSalary,
                'years' => collect($data['years'])->values(),
            ],
        ]);
    }

    private function seasonLabel(?string $startSeason, int $offset): string
    {
        if (! $startSeason) {
            return 'Year '.$offset;
        }

        if (preg_match('/^(\d{4})-(\d{4})$/', $startSeason, $matches)) {
            $start = (int) $matches[1] + $offset - 1;
            $end = (int) $matches[2] + $offset - 1;

            return $start.'-'.$end;
        }

        return $offset === 1 ? $startSeason : $startSeason.' (Year '.$offset.')';
    }
}
