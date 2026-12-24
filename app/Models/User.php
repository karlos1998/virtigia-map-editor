<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Enums\EditorAppearance;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'id',
        'login',
        'name',
        'email',
        'forum_background_src',
        'src',
        'roles',
        'permissions',
        'last_world',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        //        'password',
        //        'remember_token',
        'login',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'roles' => 'array',
            'permissions' => 'array',
            'editor_appearance' => EditorAppearance::class,
        ];
    }

    public function apiTokens(): HasMany
    {
        return $this->hasMany(UserApiToken::class);
    }

    public function aiChangeSets(): HasMany
    {
        return $this->hasMany(AiChangeSet::class);
    }

    public function hasGameMasterRole(): bool
    {
        return $this->hasRole('game_master');
    }

    public function hasAdministratorRole(): bool
    {
        return $this->hasRole('administrator');
    }

    public function hasRole(string $roleName): bool
    {
        return collect($this->roles ?? [])
            ->contains(fn (array|string $role): bool => is_array($role)
                ? ($role['name'] ?? null) === $roleName
                : $role === $roleName);
    }
}
