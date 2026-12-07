<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int|null $team_id
 * @property int|null $player_id
 * @property int|null $coach_id
 * @property int|null $start_season_id
 * @property int|null $end_season_id
 * @property Carbon|null $signed_date
 * @property int|null $total_salary
 * @property string $contract_type
 * @property string $status
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, ContractYear> $years
 * @property-read Team|null $team
 * @property-read Player|null $player
 * @property-read Coach|null $coach
 */
class Contract extends Model
{
    protected $fillable = [
        'team_id',
        'player_id',
        'coach_id',
        'type',
        'start_season_id',
        'end_season_id',
        'signed_date',
        'total_salary',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'signed_date' => 'date:Y-m-d',
            'total_salary' => 'integer',
        ];
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function player(): BelongsTo
    {
        return $this->belongsTo(Player::class);
    }

    public function coach(): BelongsTo
    {
        return $this->belongsTo(Coach::class);
    }

    public function years(): HasMany
    {
        return $this->hasMany(ContractYear::class);
    }

    public function contractYears(): HasMany
    {
        return $this->hasMany(ContractYear::class);
    }

    public function startSeason(): BelongsTo
    {
        return $this->belongsTo(Season::class, 'start_season_id');
    }

    public function endSeason(): BelongsTo
    {
        return $this->belongsTo(Season::class, 'end_season_id');
    }
}
