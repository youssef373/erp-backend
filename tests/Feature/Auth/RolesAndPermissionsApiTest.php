<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Feature tests for the dynamic roles and permissions API.
 *
 * These endpoints let the dashboard administer roles and permissions at
 * runtime instead of relying on hardcoded enums.
 */
class RolesAndPermissionsApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
    }

    /**
     * Authenticate as an admin user via Sanctum.
     */
    private function actingAsAdmin(): void
    {
        $user = User::factory()->create();
        $user->assignRole('admin');

        $this->actingAs($user, 'sanctum');
    }

    /**
     * A non-admin user cannot access the permissions endpoints.
     */
    public function test_non_admin_cannot_list_permissions(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/v1/permissions')
            ->assertForbidden();
    }

    /**
     * An admin can list all permissions.
     */
    public function test_admin_can_list_permissions(): void
    {
        $this->actingAsAdmin();

        $response = $this->getJson('/api/v1/permissions')->assertOk();

        $this->assertCount(23, $response->json('data'));
    }

    /**
     * An admin can create a new permission.
     */
    public function test_admin_can_create_permission(): void
    {
        $this->actingAsAdmin();

        $response = $this->postJson('/api/v1/permissions', [
            'name' => 'manage-inventory',
        ])->assertCreated();

        $this->assertSame('manage-inventory', $response->json('data.name'));
        $this->assertTrue(Permission::where('name', 'manage-inventory')->exists());
    }

    /**
     * Creating a duplicate permission returns a validation error.
     */
    public function test_duplicate_permission_is_rejected(): void
    {
        $this->actingAsAdmin();

        $this->postJson('/api/v1/permissions', [
            'name' => 'view-audit-log',
        ])->assertUnprocessable();
    }

    /**
     * An admin can update a permission's name.
     */
    public function test_admin_can_update_permission(): void
    {
        $permission = Permission::create(['name' => 'temp-permission', 'guard_name' => 'web']);

        $this->actingAsAdmin();

        $this->putJson('/api/v1/permissions/'.$permission->id, [
            'name' => 'renamed-permission',
        ])->assertOk();

        $this->assertSame('renamed-permission', $permission->fresh()->name);
    }

    /**
     * An admin can delete a permission.
     */
    public function test_admin_can_delete_permission(): void
    {
        $permission = Permission::create(['name' => 'temp-permission', 'guard_name' => 'web']);

        $this->actingAsAdmin();

        $this->deleteJson('/api/v1/permissions/'.$permission->id)->assertOk();

        $this->assertFalse(Permission::where('id', $permission->id)->exists());
    }

    /**
     * An admin can list all roles with their permissions.
     */
    public function test_admin_can_list_roles(): void
    {
        $this->actingAsAdmin();

        $response = $this->getJson('/api/v1/roles')->assertOk();

        $roleNames = $response->json('data');
        $this->assertCount(5, $roleNames);
    }

    /**
     * An admin can create a new role.
     */
    public function test_admin_can_create_role(): void
    {
        $this->actingAsAdmin();

        $response = $this->postJson('/api/v1/roles', [
            'name' => 'inventory-clerk',
        ])->assertCreated();

        $this->assertSame('inventory-clerk', $response->json('data.name'));
        $this->assertTrue(Role::where('name', 'inventory-clerk')->exists());
    }

    /**
     * An admin can sync a role's permissions.
     */
    public function test_admin_can_sync_role_permissions(): void
    {
        $role = Role::findByName('sales-rep');

        $this->actingAsAdmin();

        $this->putJson('/api/v1/roles/'.$role->id.'/permissions', [
            'permissions' => ['create-invoices', 'create-sales-orders'],
        ])->assertOk();

        $this->assertSame(
            ['create-invoices', 'create-sales-orders'],
            $role->fresh()->permissions->pluck('name')->sort()->values()->all(),
        );
    }

    /**
     * A non-admin cannot create a role.
     */
    public function test_non_admin_cannot_create_role(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/v1/roles', ['name' => 'test-role'])
            ->assertForbidden();
    }

    /**
     * A non-admin cannot sync role permissions.
     */
    public function test_non_admin_cannot_sync_permissions(): void
    {
        $user = User::factory()->create();
        $role = Role::findByName('sales-rep');

        $this->actingAs($user, 'sanctum')
            ->putJson('/api/v1/roles/'.$role->id.'/permissions', [
                'permissions' => ['create-invoices'],
            ])->assertForbidden();
    }

    /**
     * The /api/user endpoint reflects dynamically assigned permissions.
     */
    public function test_user_endpoint_reflects_dynamic_permissions(): void
    {
        // Create a brand-new permission dynamically
        Permission::create(['name' => 'custom-permission', 'guard_name' => 'web']);

        $user = User::factory()->create();
        $role = Role::findByName('sales-rep');
        $user->assignRole($role);

        // Sync permissions as admin
        $admin = User::factory()->create()->assignRole('admin');
        $this->actingAs($admin, 'sanctum')
            ->putJson('/api/v1/roles/'.$role->id.'/permissions', [
                'permissions' => ['create-invoices', 'custom-permission'],
            ])
            ->assertOk();

        // Re-auth as the user to pick up the updated permissions
        $this->actingAs($user, 'sanctum');

        $response = $this->getJson('/api/user')->assertOk();

        $this->assertContains('custom-permission', $response->json('permissions'));
    }

    /**
     * A user without `manage-roles` cannot delete a role.
     */
    public function test_non_admin_cannot_delete_role(): void
    {
        $role = Role::create(['name' => 'inventory-clerk', 'guard_name' => 'web']);

        $this->actingAs(User::factory()->create(), 'sanctum')
            ->deleteJson('/api/v1/roles/'.$role->id)
            ->assertForbidden();

        $this->assertModelExists($role);
    }

    /**
     * An admin can delete a role that is not built in.
     */
    public function test_admin_can_delete_custom_role(): void
    {
        $role = Role::create(['name' => 'inventory-clerk', 'guard_name' => 'web']);

        $this->actingAsAdmin();

        $this->deleteJson('/api/v1/roles/'.$role->id)->assertOk();

        $this->assertModelMissing($role);
    }

    /**
     * `manage-users` allows reading permissions but not changing them, since
     * renaming a permission changes what its holders can do.
     */
    public function test_manage_users_alone_can_read_but_not_change_permissions(): void
    {
        $permission = Permission::create(['name' => 'temp-permission', 'guard_name' => 'web']);
        $user = User::factory()->create()->givePermissionTo('manage-users');

        $this->actingAs($user, 'sanctum');

        $this->getJson('/api/v1/permissions')->assertOk();
        $this->getJson('/api/v1/permissions/'.$permission->id)->assertOk();
        $this->postJson('/api/v1/permissions', ['name' => 'another-permission'])->assertForbidden();
        $this->putJson('/api/v1/permissions/'.$permission->id, ['name' => 'renamed'])->assertForbidden();
        $this->deleteJson('/api/v1/permissions/'.$permission->id)->assertForbidden();

        $this->assertSame('temp-permission', $permission->fresh()->name);
        $this->assertFalse(Permission::where('name', 'another-permission')->exists());
    }

    /**
     * A permission the code checks by name can be neither renamed nor deleted.
     */
    public function test_built_in_permission_cannot_be_renamed_or_deleted(): void
    {
        $permission = Permission::findByName('manage-roles', 'web');

        $this->actingAsAdmin();

        $this->putJson('/api/v1/permissions/'.$permission->id, ['name' => 'administer-roles'])
            ->assertConflict()
            ->assertJsonPath('error.code', 'permission.built_in');
        $this->deleteJson('/api/v1/permissions/'.$permission->id)
            ->assertConflict()
            ->assertJsonPath('error.code', 'permission.built_in');

        $this->assertSame('manage-roles', $permission->fresh()->name);
    }

    /**
     * A built-in role can be neither renamed nor deleted.
     */
    public function test_built_in_role_cannot_be_renamed_or_deleted(): void
    {
        $role = Role::findByName('admin', 'web');

        $this->actingAsAdmin();

        $this->putJson('/api/v1/roles/'.$role->id, ['name' => 'superuser'])
            ->assertConflict()
            ->assertJsonPath('error.code', 'role.built_in');
        $this->deleteJson('/api/v1/roles/'.$role->id)
            ->assertConflict()
            ->assertJsonPath('error.code', 'role.built_in');

        $this->assertSame('admin', $role->fresh()->name);
    }

    /**
     * Saving a built-in role or permission under its current name is allowed.
     */
    public function test_built_in_records_accept_an_update_that_keeps_their_name(): void
    {
        $this->actingAsAdmin();

        $this->putJson('/api/v1/roles/'.Role::findByName('admin', 'web')->id, ['name' => 'admin'])
            ->assertOk();
        $this->putJson('/api/v1/permissions/'.Permission::findByName('manage-roles', 'web')->id, ['name' => 'manage-roles'])
            ->assertOk();
    }

    /**
     * The admin role always keeps `manage-roles`, so role management cannot
     * lock everyone out.
     */
    public function test_admin_role_cannot_lose_manage_roles(): void
    {
        $role = Role::findByName('admin', 'web');

        $this->actingAsAdmin();

        $this->putJson('/api/v1/roles/'.$role->id.'/permissions', ['permissions' => ['view-reports']])
            ->assertUnprocessable()
            ->assertJsonPath('error.errors.permissions.0', 'The admin role must keep the manage-roles permission.');

        $this->assertTrue($role->fresh()->hasPermissionTo('manage-roles'));
    }

    /**
     * Syncing an empty list removes every permission from the role.
     */
    public function test_admin_can_remove_every_permission_from_a_role(): void
    {
        $role = Role::findByName('sales-rep', 'web');

        $this->actingAsAdmin();

        $this->putJson('/api/v1/roles/'.$role->id.'/permissions', ['permissions' => []])->assertOk();

        $this->assertSame(0, $role->permissions()->count());
    }

    /**
     * A sync without a permissions list is rejected instead of clearing the role.
     */
    public function test_sync_without_a_permissions_list_is_rejected(): void
    {
        $role = Role::findByName('sales-rep', 'web');

        $this->actingAsAdmin();

        $this->putJson('/api/v1/roles/'.$role->id.'/permissions', [])->assertUnprocessable();

        $this->assertSame(5, $role->permissions()->count());
    }

    /**
     * Clients cannot choose the guard: roles and permissions always use `web`.
     */
    #[TestWith(['/api/v1/roles', Role::class])]
    #[TestWith(['/api/v1/permissions', Permission::class])]
    public function test_guard_name_from_the_client_is_ignored(string $url, string $model): void
    {
        $this->actingAsAdmin();

        $id = $this->postJson($url, ['name' => 'custom', 'guard_name' => 'api'])
            ->assertCreated()
            ->assertJsonPath('data.guard_name', 'web')
            ->json('data.id');
        $this->putJson($url.'/'.$id, ['name' => 'custom', 'guard_name' => 'api'])->assertOk();

        $this->assertSame('web', $model::query()->findOrFail($id)->guard_name);
    }

    /**
     * A permission belonging to another guard is a validation error, not a 500.
     */
    public function test_sync_rejects_a_permission_from_another_guard(): void
    {
        Permission::create(['name' => 'api-only', 'guard_name' => 'api']);
        $role = Role::findByName('sales-rep', 'web');

        $this->actingAsAdmin();

        $this->putJson('/api/v1/roles/'.$role->id.'/permissions', ['permissions' => ['api-only']])
            ->assertUnprocessable();
    }

    /**
     * A removed permission stops applying even when another request cached the
     * old grants just before the sync was committed.
     */
    public function test_removed_permission_does_not_survive_in_a_stale_cache(): void
    {
        $role = Role::findByName('sales-rep', 'web');
        $salesRep = User::factory()->create()->assignRole($role);
        $cacheKey = config('permission.cache.key');

        $this->assertTrue(Gate::forUser($salesRep)->allows('record-payments'));
        $staleGrants = Cache::get($cacheKey);
        $this->assertNotNull($staleGrants);

        $this->actingAsAdmin();
        Event::listen(TransactionCommitted::class, fn () => Cache::put($cacheKey, $staleGrants));

        $this->putJson('/api/v1/roles/'.$role->id.'/permissions', ['permissions' => ['create-invoices']])
            ->assertOk();

        $this->assertFalse(Gate::forUser($salesRep->fresh())->allows('record-payments'));
    }

    /**
     * The admin role always keeps `manage-users`, since no other role can have it.
     */
    public function test_admin_role_cannot_lose_manage_users(): void
    {
        $role = Role::findByName('admin', 'web');

        $this->actingAsAdmin();

        $this->putJson('/api/v1/roles/'.$role->id.'/permissions', ['permissions' => ['manage-roles']])
            ->assertUnprocessable()
            ->assertJsonPath('error.errors.permissions.0', 'The admin role must keep the manage-users permission.');

        $this->assertTrue($role->fresh()->hasPermissionTo('manage-users'));
    }

    /**
     * Only Admins manage users, so neither a built-in nor a custom role can be
     * given `manage-users`.
     */
    #[TestWith(['manager'])]
    #[TestWith(['inventory-clerk'])]
    public function test_manage_users_cannot_be_given_to_another_role(string $name): void
    {
        $role = Role::findOrCreate($name, 'web');

        $this->actingAsAdmin();

        $this->putJson('/api/v1/roles/'.$role->id.'/permissions', ['permissions' => ['view-reports', 'manage-users']])
            ->assertUnprocessable()
            ->assertJsonPath('error.errors.permissions.0', 'Only the admin role can have the manage-users permission.');

        $this->assertFalse($role->fresh()->hasPermissionTo('manage-users'));
    }

    /**
     * Deleting a role someone holds could leave them without any role.
     */
    public function test_role_assigned_to_a_user_cannot_be_deleted(): void
    {
        $role = Role::create(['name' => 'inventory-clerk', 'guard_name' => 'web']);
        $user = User::factory()->create()->assignRole($role);

        $this->actingAsAdmin();

        $this->deleteJson('/api/v1/roles/'.$role->id)
            ->assertConflict()
            ->assertJsonPath('error.code', 'role.in_use');

        $this->assertTrue($user->fresh()->hasRole('inventory-clerk'));
    }
}
