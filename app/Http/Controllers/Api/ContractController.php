<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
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

        if (Schema::hasColumn('contracts', 'type')) {
            $query->where('c.type', $type);
        } elseif (Schema::hasColumn('contracts', $type.'_id')) {
            $query->whereNotNull('c.'.$type.'_id');
        } else {
            $query->whereRaw('1 = 0');
        }
        $otherPersonId = $type === 'player' ? 'coach_id' : 'player_id';
        if (Schema::hasColumn('contracts', $otherPersonId)) {
            $query->whereNull('c.'.$otherPersonId);
        }

        $query
            ->when(Schema::hasColumn('contracts', 'status'), fn ($q) => $q->where('c.status', 'active'))
            ->when(! Schema::hasColumn('contracts', 'status') && Schema::hasColumn('contracts', 'is_active'), fn ($q) => $q->where('c.is_active', true))
            ->when($teamId, fn ($q) => $q->where('c.team_id', $teamId))
            ->orderBy('c.team_id')
            ->orderBy('c.id');

        $columns = ['c.id', 'c.team_id', 'c.total_salary', 't.name as team_name'];
        foreach (['player_id', 'coach_id', 'start_season_id', 'end_season_id', 'signed_date'] as $column) {
            if (Schema::hasColumn('contracts', $column)) {
                $columns[] = 'c.'.$column;
            }
        }
        if (Schema::hasColumn('contracts', 'contract_type')) {
            $columns[] = 'c.contract_type as contract_kind';
        } elseif (Schema::hasColumn('contracts', 'type')) {
            $columns[] = 'c.type as contract_kind';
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
                'signed_date' => $contract->signed_date ?? null,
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
            'signed_date' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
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

        $result = DB::transaction(function () use ($id, $data, $teamId, $totalSalary) {
            $contractQuery = DB::table('contracts')->where('id', $id);
            if ($teamId) {
                $contractQuery->where('team_id', $teamId);
            }
            $contract = $contractQuery->lockForUpdate()->first();
            abort_unless($contract !== null, 404, 'Contract not found.');
            if ((Schema::hasColumn('contracts', 'status') && $contract->status !== 'active')
                || (Schema::hasColumn('contracts', 'is_active') && ! $contract->is_active)) {
                abort(404, 'Contract not found.');
            }
            abort_unless(Schema::hasColumn('contracts', 'signed_date'), 422, 'Run the contract date migration before editing this contract.');
            abort_unless(Schema::hasTable('contract_years'), 422, 'Contract salary years are not available.');

            $years = collect($data['years'])->keyBy('year_number');
            $duration = $years->count();
            $requestedYears = collect($data['years'])
                ->pluck('year_number')
                ->map(fn ($yearNumber) => (int) $yearNumber)
                ->sort()
                ->values();
            if ($requestedYears->all() !== range(1, $duration)) {
                throw ValidationException::withMessages([
                    'years' => ['Salary years must be numbered consecutively from one.'],
                ]);
            }

            $rows = DB::table('contract_years')
                ->where('contract_id', $contract->id)
                ->orderBy('id')
                ->get();
            $signedDate = array_key_exists('signed_date', $data)
                ? $data['signed_date']
                : ($contract->signed_date ?? null);
            $updates = ['total_salary' => $totalSalary];
            if (array_key_exists('signed_date', $data) && Schema::hasColumn('contracts', 'signed_date')) {
                $updates['signed_date'] = $data['signed_date'];
            }
            if (Schema::hasColumn('contracts', 'updated_at')) {
                $updates['updated_at'] = now();
            }

            $hasSeasonId = Schema::hasColumn('contract_years', 'season_id');
            $seasonIdsByYear = [];
            if ($hasSeasonId) {
                $rowsByYear = $rows->values()->mapWithKeys(fn ($row, $index) => [
                    (int) ($row->year_number ?? ($index + 1)) => $row,
                ]);
                $seasonIdsByYear = $this->seasonIdsForContractYears($contract, $rowsByYear, $duration);
                $yearNumbers = Schema::hasColumn('contract_years', 'year_number');
                $hasCreatedAt = Schema::hasColumn('contract_years', 'created_at');
                $hasUpdatedAt = Schema::hasColumn('contract_years', 'updated_at');

                foreach ($years as $yearNumber => $year) {
                    $yearNumber = (int) $yearNumber;
                    $row = $rowsByYear->get($yearNumber);
                    $yearUpdates = ['salary' => $year['salary']];
                    if ($yearNumbers && $row && $row->year_number === null) {
                        $yearUpdates['year_number'] = $yearNumber;
                    }
                    if ($hasUpdatedAt) {
                        $yearUpdates['updated_at'] = now();
                    }

                    if ($row) {
                        DB::table('contract_years')->where('id', $row->id)->update($yearUpdates);

                        continue;
                    }

                    $newYear = [
                        'contract_id' => $contract->id,
                        'season_id' => $seasonIdsByYear[$yearNumber] ?? null,
                        'salary' => $year['salary'],
                    ];
                    if ($yearNumbers) {
                        $newYear['year_number'] = $yearNumber;
                    }
                    if ($hasCreatedAt) {
                        $newYear['created_at'] = now();
                    }
                    if ($hasUpdatedAt) {
                        $newYear['updated_at'] = now();
                    }
                    DB::table('contract_years')->insert($newYear);
                }

                foreach ($rowsByYear as $yearNumber => $row) {
                    if ((int) $yearNumber > $duration) {
                        DB::table('contract_years')->where('id', $row->id)->delete();
                    }
                }
            } else {
                $row = $rows->first();
                $salaryUpdates = [];
                foreach (range(1, 5) as $yearNumber) {
                    $column = 'year_'.$yearNumber;
                    if (Schema::hasColumn('contract_years', $column)) {
                        $salaryUpdates[$column] = isset($years[$yearNumber])
                            ? $years[$yearNumber]['salary']
                            : null;
                    }
                }
                if (Schema::hasColumn('contract_years', 'salary') && isset($years[1])) {
                    $salaryUpdates['salary'] = $years[1]['salary'];
                }
                if (Schema::hasColumn('contract_years', 'updated_at')) {
                    $salaryUpdates['updated_at'] = now();
                }
                if ($row) {
                    DB::table('contract_years')->where('id', $row->id)->update($salaryUpdates);
                } else {
                    $newYear = ['contract_id' => $contract->id] + $salaryUpdates;
                    if (Schema::hasColumn('contract_years', 'created_at')) {
                        $newYear['created_at'] = now();
                    }
                    DB::table('contract_years')->insert($newYear);
                }
            }

            if ($hasSeasonId && Schema::hasColumn('contracts', 'end_season_id')) {
                $updates['end_season_id'] = $seasonIdsByYear[$duration] ?? null;
            }
            DB::table('contracts')->where('id', $contract->id)->update($updates);

            return [
                'signed_date' => $signedDate,
                'years' => collect($data['years'])->values(),
            ];
        });

        return response()->json([
            'message' => 'Contract updated.',
            'contract' => [
                'id' => $id,
                'total_salary' => $totalSalary,
                'signed_date' => $result['signed_date'],
                'years' => $result['years'],
            ],
        ]);
    }

    private function seasonIdsForContractYears(object $contract, Collection $rowsByYear, int $duration): array
    {
        if (! Schema::hasTable('seasons')) {
            return [];
        }

        $orderColumn = Schema::hasColumn('seasons', 'starts_at')
            ? 'starts_at'
            : collect(['season_year', 'year', 'name'])
                ->first(fn ($column) => Schema::hasColumn('seasons', $column));
        $query = DB::table('seasons')->orderBy($orderColumn ?: 'id')->orderBy('id');
        $seasonIds = $query->pluck('id')->map(fn ($id) => (int) $id)->values();
        $baseSeasonId = $contract->start_season_id ?? null;
        $baseYearNumber = 1;

        if (! $baseSeasonId) {
            foreach ($rowsByYear as $yearNumber => $row) {
                if (! empty($row->season_id)) {
                    $baseSeasonId = $row->season_id;
                    $baseYearNumber = (int) $yearNumber;
                    break;
                }
            }
        }

        $baseIndex = $baseSeasonId
            ? $seasonIds->search(fn ($id) => $id === (int) $baseSeasonId)
            : false;
        if ($baseIndex === false) {
            return [];
        }

        $seasonIdsByYear = [];
        for ($yearNumber = 1; $yearNumber <= $duration; $yearNumber++) {
            $existing = $rowsByYear->get($yearNumber);
            if ($existing && ! empty($existing->season_id)) {
                $seasonIdsByYear[$yearNumber] = (int) $existing->season_id;

                continue;
            }

            $seasonIndex = $baseIndex + $yearNumber - $baseYearNumber;
            $seasonIdsByYear[$yearNumber] = $seasonIds->get($seasonIndex);
        }

        return $seasonIdsByYear;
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
