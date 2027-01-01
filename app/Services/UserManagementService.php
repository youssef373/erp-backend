<?php

namespace App\Services;

use App\Enums\UserRole;
use App\Exceptions\LastActiveAdmin;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

/**
 * Creates and edits users and their roles.
 *
 * Every change to an existing user goes through here, so there is always at
 * least one active Admin left.
 */
final class UserManagementService
{
    /**
     * Creates an active user with the given roles.
     *
     * @param  array{name: string, email: string, password: string, roles: list<string>}  $attributes
     *
     * @throws ValidationException When the email was taken or a role was deleted
     *                             in the meantime.
     */
    public function create(array $attributes): User
    {
        // Hashed here because the model's `hashed` cast would store a password
        // that looks like a hash as it is.
        $attributes['password'] = Hash::make($attributes['password']);

        return DB::transaction(function () use ($attributes): User {
            $roles = $this->lockRoles($attributes['roles']);

            $user = new User([
                ...Arr::only($attributes, ['name', 'email', 'password']),
                'is_active' => true,
            ]);

            $this->save($user);

            return $user->assignRole($roles)->load('roles');
        });
    }

    /**
     * Changes the given fields of a user and leaves the others alone. `roles`
     * replaces all of the user's current roles.
     *
     * Deactivating the user or resetting their password also cancels their API
     * tokens and "remember me".
     *
     * @param  array{name?: string, email?: string, password?: string, roles?: list<string>, is_active?: bool}  $changes
     *
     * @throws LastActiveAdmin When no active Admin would be left.
     * @throws ValidationException When the email was taken or a role was deleted
     *                             in the meantime.
     */
    public function update(User $user, array $changes): User
    {
        if (isset($changes['password'])) {
            $changes['password'] = Hash::make($changes['password']);
        }

        return DB::transaction(function () use ($user, $changes): User {
            // This lock makes competing changes wait for each other. It has to be
            // the first query: MySQL would otherwise keep reading the data as it
            // was before the wait.
            Role::query()->where('name', UserRole::Admin->value)->lockForUpdate()->firstOrFail();

            $roles = isset($changes['roles']) ? $this->lockRoles($changes['roles']) : null;

            $user = User::query()->lockForUpdate()->findOrFail($user->getKey());
            $wasActive = $user->is_active;

            $user->fill(Arr::only($changes, ['name', 'email', 'password', 'is_active']));

            $this->ensureAnActiveAdminRemains($user, $wasActive, $changes['roles'] ?? null);

            $isDeactivated = $wasActive && ! $user->is_active;

            if ($isDeactivated || isset($changes['password'])) {
                $user->tokens()->delete();
                $user->setRememberToken(Str::random(60));
            }

            $this->save($user);

            if ($roles !== null) {
                $user->syncRoles($roles);
            }

            return $user->load('roles');
        });
    }

    /**
     * Loads the roles and keeps them from being deleted until the transaction
     * ends. The form check has passed, but one can be deleted since.
     *
     * @param  list<string>  $names
     * @return Collection<int, Role>
     *
     * @throws ValidationException When a role no longer exists.
     */
    private function lockRoles(array $names): Collection
    {
        $roles = Role::query()->where('guard_name', 'web')->whereIn('name', $names)->sharedLock()->get();

        if ($roles->count() !== count($names)) {
            throw ValidationException::withMessages([
                'roles' => __('validation.exists', ['attribute' => 'roles']),
            ]);
        }

        return $roles;
    }

    /**
     * Saves the user. Another request can take the email after the form check,
     * and the database error for that contains the password hash, so it is
     * replaced with the usual validation error.
     *
     * @throws ValidationException When the email is already taken.
     */
    private function save(User $user): void
    {
        try {
            $user->save();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages([
                'email' => __('validation.unique', ['attribute' => 'email']),
            ]);
        }
    }

    /**
     * Refuses a change that takes away the last active Admin.
     *
     * @param  User  $user  The user with the new values filled in but not saved.
     * @param  list<string>|null  $newRoles  The roles to set, or null to keep the current ones.
     *
     * @throws LastActiveAdmin When no active Admin would be left.
     */
    private function ensureAnActiveAdminRemains(User $user, bool $wasActive, ?array $newRoles): void
    {
        $admin = UserRole::Admin->value;

        if (! $wasActive || ! $user->hasRole($admin)) {
            return;
        }

        $keepsRole = $newRoles === null || in_array($admin, $newRoles, true);

        if ($user->is_active && $keepsRole) {
            return;
        }

        $anotherIsActive = User::role($admin)
            ->whereKeyNot($user->getKey())
            ->where('is_active', true)
            ->lockForUpdate()
            ->exists();

        if (! $anotherIsActive) {
            throw LastActiveAdmin::cannotBeRemoved();
        }
    }
}
