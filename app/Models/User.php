<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;

#[Fillable(['name', 'email', 'password', 'is_active'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, HasRoles, Notifiable;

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
            'is_active' => 'boolean',
        ];
    }

    /**
     * The names of every permission the user's roles (or direct grants) allow.
     *
     * @return list<string>
     */
    public function permissionNames(): array
    {
        return $this->getAllPermissions()->pluck('name')->sort()->values()->all();
    }

    /**
     * What the SPA needs to know about the signed-in user.
     *
     * @return array{id: int, name: string, email: string, roles: list<string>, permissions: list<string>}
     */
    public function toSessionArray(): array
    {
        return [
            ...$this->only(['id', 'name', 'email']),
            'roles' => $this->getRoleNames()->sort()->values()->all(),
            'permissions' => $this->permissionNames(),
        ];
    }
}
