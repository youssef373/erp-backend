<?php

namespace Database\Seeders;

use App\Enums\UserPermission;
use App\Enums\UserRole;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

class RolesAndPermissionsSeeder extends Seeder
{
    /**
     * Writes the roles and permissions to the database. Safe to run on every
     * deploy: a new role gets everything UserRole lists, while an existing role
     * only gains permissions created by this run, so changes an Admin made are kept.
     * The exceptions are the locked permissions: Admin always gets `manage-users`
     * and `manage-roles` back, and every other role loses `manage-users`.
     *
     * It runs in one transaction: a run that failed halfway would otherwise leave
     * permissions that the next run no longer treats as new.
     */
    public function run(PermissionRegistrar $registrar): void
    {
        $registrar->forgetCachedPermissions();

        DB::transaction(function () use ($registrar): void {
            $newPermissions = [];

            foreach (UserPermission::cases() as $permission) {
                if (Permission::findOrCreate($permission->value, 'web')->wasRecentlyCreated) {
                    $newPermissions[] = $permission;
                }
            }

            // DatabaseSeeder mutes model events, so the package cannot flush its own cache.
            $registrar->forgetCachedPermissions();

            foreach (UserRole::cases() as $userRole) {
                $role = Role::findOrCreate($userRole->value, 'web');

                $role->givePermissionTo(array_filter(
                    $userRole->permissions(),
                    fn (UserPermission $permission): bool => $role->wasRecentlyCreated
                        || in_array($permission, $newPermissions, true),
                ));
            }

            Role::findByName(UserRole::Admin->value, 'web')
                ->givePermissionTo([UserPermission::ManageUsers, UserPermission::ManageRoles]);

            Role::query()
                ->where('name', '!=', UserRole::Admin->value)
                ->whereRelation('permissions', 'name', UserPermission::ManageUsers->value)
                ->get()
                ->each(fn (Role $role) => $role->revokePermissionTo(UserPermission::ManageUsers));
        });

        $registrar->forgetCachedPermissions();
    }
}
