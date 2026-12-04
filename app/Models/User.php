<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use App\Models\Team;

/**
 * @property int $id
 * @property string $email
 * @property string $password_hash
 * @property string $role
 * @property string|null $team_name
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property-read Team|null $team
 */
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;
    public $timestamps = false;
    protected $table = 'accounts';
    
    protected $fillable = [
        'name',
        'full_name',
        'email',
        'password_hash',
        'role',
        'team_id',
        'is_active',
    ];

    protected $hidden = [
        'password_hash',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password_hash' => 'hashed',
            'is_active' => 'boolean',
        ];
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function getTeamIdAttribute(mixed $value): ?int
    {
        if ($value !== null) {
            return (int) $value;
        }

        $teamName = trim((string) ($this->attributes['team_name'] ?? ''));
        if ($teamName === '') {
            return null;
        }

        $teamId = Team::query()->where('name', $teamName)->value('id');

        return $teamId === null ? null : (int) $teamId;
    }

    public function isAdmin(): bool
    {
        return $this->role === 'admin';
    }

    public function isTeam(): bool
    {
        return $this->role === 'team';
    }

    public function toAuthArray(): array
    {
        $team = $this->team_id === null
            ? null
            : Team::query()->find($this->team_id);

        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'role' => $this->role,
            'team_id' => $this->team_id,
            'team_name' => $team?->name ?? ($this->attributes['team_name'] ?? null),
        ];
    }
    public function getAuthPassword()
    {
        return $this->password_hash;
    }
}
