<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Feature tests for BE-7: the five PRD roles, their permissions, and what a
 * user holding them can reach.
 */
class RolesAndPermissionsTest extends TestCase
{
    use RefreshDatabase;

    /**
     * What each role other than Admin may do, copied from the PRD role table.
     */
    private const ROLE_PERMISSIONS = [
        'manager' => [
            'approve-credit-limit-overrides',
            'approve-purchase-orders',
            'approve-stock-adjustments',
            'cancel-confirmed-documents',
            'close-document-remainders',
            'view-reports',
        ],
        'purchasing-officer' => [
            'confirm-purchase-orders',
            'create-purchase-orders',
            'manage-suppliers',
        ],
        'sales-rep' => [
            'create-invoices',
            'create-quotations',
            'create-sales-orders',
            'manage-customers',
            'record-payments',
        ],
        'warehouse-keeper' => [
            'record-deliveries',
            'record-goods-receipts',
            'run-stock-counts',
            'transfer-stock',
        ],
    ];

    /**
     * What only Admin may do.
     */
    private const ADMIN_ONLY_PERMISSIONS = [
        'edit-business-settings',
        'manage-roles',
        'manage-users',
        'view-audit-log',
        'view-business-settings',
    ];

    /**
     * Seeds the roles and permissions before every test.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
    }

    /**
     * Exactly the five PRD roles are seeded.
     */
    public function test_seeds_exactly_the_five_prd_roles(): void
    {
        $this->assertEqualsCanonicalizing(
            ['admin', 'manager', 'purchasing-officer', 'sales-rep', 'warehouse-keeper'],
            Role::query()->pluck('name')->all(),
        );
    }

    /**
     * Each role other than Admin gets exactly what the PRD role table allows.
     */
    #[DataProvider('nonAdminRoles')]
    public function test_role_grants_only_its_prd_permissions(string $role): void
    {
        $this->assertSame(
            self::ROLE_PERMISSIONS[$role],
            $this->userWithRoles($role)->permissionNames(),
        );
    }

    /**
     * @return array<string, array{string}>
     */
    public static function nonAdminRoles(): array
    {
        return [
            'manager' => ['manager'],
            'purchasing officer' => ['purchasing-officer'],
            'sales rep' => ['sales-rep'],
            'warehouse keeper' => ['warehouse-keeper'],
        ];
    }

    /**
     * Admin can do everything any other role can, plus the Admin-only actions.
     */
    public function test_admin_grants_every_permission(): void
    {
        $expected = array_merge(self::ADMIN_ONLY_PERMISSIONS, ...array_values(self::ROLE_PERMISSIONS));
        sort($expected);

        $this->assertSame($expected, $this->userWithRoles('admin')->permissionNames());
    }

    /**
     * A user holding two roles gets the union of their permissions.
     */
    public function test_user_with_several_roles_gets_the_union_of_their_permissions(): void
    {
        $expected = array_merge(
            self::ROLE_PERMISSIONS['purchasing-officer'],
            self::ROLE_PERMISSIONS['warehouse-keeper'],
        );
        sort($expected);

        $user = $this->userWithRoles('purchasing-officer', 'warehouse-keeper');

        $this->assertSame($expected, $user->permissionNames());
    }

    /**
     * Seeding again keeps the changes an Admin made, without duplicating anything.
     */
    public function test_reseeding_keeps_dashboard_changes_without_duplicates(): void
    {
        $permissionCount = Permission::query()->count();
        Role::findByName('sales-rep')->syncPermissions(['create-invoices', 'create-purchase-orders']);

        $this->seed(RolesAndPermissionsSeeder::class);

        $this->assertSame(5, Role::query()->count());
        $this->assertSame($permissionCount, Permission::query()->count());
        $this->assertSame(
            ['create-invoices', 'create-purchase-orders'],
            $this->userWithRoles('sales-rep')->permissionNames(),
        );
    }

    /**
     * A permission added in a later release reaches the existing roles that
     * list it, and leaves their other permissions alone.
     */
    public function test_reseeding_grants_a_newly_introduced_permission(): void
    {
        Permission::findByName('record-payments')->delete();
        Role::findByName('sales-rep')->syncPermissions(['create-invoices']);

        $this->seed(RolesAndPermissionsSeeder::class);

        $this->assertSame(
            ['create-invoices', 'record-payments'],
            $this->userWithRoles('sales-rep')->permissionNames(),
        );
        $this->assertTrue($this->userWithRoles('admin')->can('record-payments'));
        $this->assertFalse($this->userWithRoles('manager')->can('record-payments'));
    }

    /**
     * An Admin reaches the audit log and the business settings.
     */
    #[DataProvider('adminOnlyEndpoints')]
    public function test_admin_can_reach_admin_only_endpoint(string $url): void
    {
        $this->actingAs($this->userWithRoles('admin'), 'sanctum')
            ->getJson($url)
            ->assertOk();
    }

    /**
     * Holding every non-Admin role still does not open the Admin-only endpoints.
     */
    #[DataProvider('adminOnlyEndpoints')]
    public function test_non_admin_gets_403_on_admin_only_endpoint(string $url): void
    {
        $user = $this->userWithRoles(...array_keys(self::ROLE_PERMISSIONS));

        $this->actingAs($user, 'sanctum')->getJson($url)->assertForbidden();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function adminOnlyEndpoints(): array
    {
        return [
            'audit log' => ['/api/v1/audit-entries'],
            'business settings' => ['/api/v1/settings'],
        ];
    }

    /**
     * Roles also apply to a client signing requests with a Sanctum bearer token.
     */
    public function test_role_applies_to_a_bearer_token_request(): void
    {
        $token = $this->userWithRoles('admin')->createToken('test')->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/audit-entries')->assertOk();
    }

    /**
     * The user endpoint lists the signed-in user's roles and combined permissions.
     */
    public function test_user_endpoint_lists_roles_and_permissions(): void
    {
        $user = $this->userWithRoles('warehouse-keeper', 'purchasing-officer');
        $expected = array_merge(
            self::ROLE_PERMISSIONS['purchasing-officer'],
            self::ROLE_PERMISSIONS['warehouse-keeper'],
        );
        sort($expected);

        $response = $this->actingAs($user, 'sanctum')->getJson('/api/user')->assertOk();

        $this->assertSame(['purchasing-officer', 'warehouse-keeper'], $response->json('roles'));
        $this->assertSame($expected, $response->json('permissions'));
    }

    /**
     * Signing in returns the roles and permissions, so the SPA can build its menu.
     */
    public function test_login_returns_roles_and_permissions(): void
    {
        $user = $this->userWithRoles('sales-rep');

        $response = $this->withHeader('Referer', config('app.url'))
            ->postJson('/api/login', ['email' => $user->email, 'password' => 'password'])
            ->assertOk();

        $this->assertSame(['sales-rep'], $response->json('roles'));
        $this->assertSame(self::ROLE_PERMISSIONS['sales-rep'], $response->json('permissions'));
    }

    /**
     * The local development user can administer the system after seeding.
     */
    public function test_database_seeder_makes_the_test_user_an_admin(): void
    {
        $this->seed(DatabaseSeeder::class);

        $user = User::query()->where('email', 'test@example.com')->sole();

        $this->assertTrue($user->hasRole('admin'));
    }

    /**
     * Outside local and testing, seeding never creates the account with the
     * publicly known password.
     */
    #[TestWith(['production'])]
    #[TestWith(['staging'])]
    public function test_database_seeder_skips_the_test_user_when_deployed(string $environment): void
    {
        $this->app->detectEnvironment(fn (): string => $environment);

        $this->app->make(DatabaseSeeder::class)->setContainer($this->app)->__invoke();

        $this->assertSame(0, User::query()->count());
        $this->assertSame(5, Role::query()->count());
    }

    /**
     * Creates a user holding the given roles.
     */
    private function userWithRoles(string ...$roles): User
    {
        return User::factory()->create()->assignRole(...$roles);
    }

    /**
     * Each deploy repairs the locked permissions: Admin has both of them, and no
     * other role has `manage-users`.
     */
    public function test_reseeding_restores_the_locked_permissions(): void
    {
        Role::findByName('admin')->revokePermissionTo(['manage-users', 'manage-roles']);
        Role::findByName('manager')->givePermissionTo('manage-users');
        Role::create(['name' => 'inventory-clerk'])->givePermissionTo('manage-users');

        $this->seed(RolesAndPermissionsSeeder::class);

        $this->assertTrue($this->userWithRoles('admin')->can('manage-users'));
        $this->assertTrue($this->userWithRoles('admin')->can('manage-roles'));
        $this->assertFalse($this->userWithRoles('manager')->can('manage-users'));
        $this->assertTrue($this->userWithRoles('manager')->can('view-reports'));
        $this->assertFalse($this->userWithRoles('inventory-clerk')->can('manage-users'));
    }
}
