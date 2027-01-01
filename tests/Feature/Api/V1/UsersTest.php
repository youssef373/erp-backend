<?php

namespace Tests\Feature\Api\V1;

use App\Models\User;
use App\Services\UserManagementService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/**
 * Feature tests for the BE-8 user endpoints, which only an Admin can use.
 */
class UsersTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Seeds the built-in roles.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
    }

    /**
     * Every other role, including Manager, is refused on all user endpoints.
     */
    #[TestWith(['manager'])]
    #[TestWith(['purchasing-officer'])]
    #[TestWith(['sales-rep'])]
    #[TestWith(['warehouse-keeper'])]
    public function test_only_an_admin_can_manage_users(string $role): void
    {
        $target = User::factory()->create(['name' => 'Target'])->assignRole('sales-rep');
        $this->actingAs(User::factory()->create()->assignRole($role), 'sanctum');

        $this->getJson('/api/v1/users')->assertForbidden();
        $this->getJson('/api/v1/users/'.$target->id)->assertForbidden();
        $this->postJson('/api/v1/users', $this->validUser())->assertForbidden();
        $this->putJson('/api/v1/users/'.$target->id, ['name' => 'Changed', 'is_active' => false])->assertForbidden();

        $this->assertSame('Target', $target->fresh()->name);
        $this->assertTrue($target->fresh()->is_active);
        $this->assertSame(2, User::query()->count());
    }

    /**
     * A guest is refused.
     */
    public function test_guest_is_refused(): void
    {
        $this->getJson('/api/v1/users')->assertUnauthorized();
    }

    /**
     * The list is ordered by name and includes deactivated users.
     */
    public function test_lists_users_by_name_with_roles_and_state(): void
    {
        $this->actingAs($this->admin(['name' => 'Basma']), 'sanctum');
        User::factory()->create(['name' => 'Chadi'])->assignRole('warehouse-keeper', 'sales-rep');
        User::factory()->inactive()->create(['name' => 'Ahmed'])->assignRole('manager');

        $response = $this->getJson('/api/v1/users')
            ->assertOk()
            ->assertJsonPath('meta', ['current_page' => 1, 'last_page' => 1, 'per_page' => 15, 'total' => 3]);

        $this->assertSame(['Ahmed', 'Basma', 'Chadi'], $response->json('data.*.name'));
        $this->assertSame([false, true, true], $response->json('data.*.is_active'));
        $this->assertSame(
            [['manager'], ['admin'], ['sales-rep', 'warehouse-keeper']],
            array_column($response->json('data'), 'roles'),
        );
    }

    /**
     * One request cannot load the whole table.
     */
    public function test_page_size_is_capped(): void
    {
        $this->actingAs($this->admin(), 'sanctum');

        $this->getJson('/api/v1/users?per_page=100')->assertOk()->assertJsonPath('meta.per_page', 100);
        $this->getJson('/api/v1/users?per_page=101')->assertUnprocessable();
    }

    /**
     * An Admin can look up one user.
     */
    public function test_shows_one_user(): void
    {
        $user = User::factory()->create()->assignRole('sales-rep');
        $this->actingAs($this->admin(), 'sanctum');

        $this->getJson('/api/v1/users/'.$user->id)
            ->assertOk()
            ->assertJsonPath('data', [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'is_active' => true,
                'roles' => ['sales-rep'],
            ]);
    }

    /**
     * A new user signs in with the password the Admin chose, which is never
     * returned.
     */
    public function test_admin_creates_a_user_who_can_sign_in(): void
    {
        $this->actingAs($this->admin(), 'sanctum');

        $response = $this->postJson('/api/v1/users', $this->validUser())
            ->assertCreated()
            ->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.roles', ['sales-rep']);

        $this->assertSame(['id', 'name', 'email', 'is_active', 'roles'], array_keys($response->json('data')));
        $this->postJson('/api/login', ['email' => 'mona@example.com', 'password' => 'first-password'])->assertOk();
    }

    /**
     * 72 bytes is the most bcrypt reads, so it is still accepted.
     */
    public function test_password_of_72_bytes_is_accepted(): void
    {
        $this->actingAs($this->admin(), 'sanctum');

        $this->postJson('/api/v1/users', [...$this->validUser(), 'password' => str_repeat('a', 72)])
            ->assertCreated();
    }

    /**
     * Invalid details are refused when creating a user.
     *
     * @param  array<string, mixed>  $changes
     */
    #[DataProvider('invalidNewUsers')]
    public function test_invalid_user_is_rejected(array $changes, string $field): void
    {
        $this->actingAs($this->admin(['email' => 'taken@example.com']), 'sanctum');

        $this->postJson('/api/v1/users', [...$this->validUser(), ...$changes])
            ->assertUnprocessable()
            ->assertJsonStructure(['error' => ['errors' => [$field]]]);

        $this->assertSame(1, User::query()->count());
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidNewUsers(): array
    {
        return [
            'missing name' => [['name' => null], 'name'],
            'malformed email' => [['email' => 'not-an-email'], 'email'],
            'email already used' => [['email' => 'taken@example.com'], 'email'],
            'short password' => [['password' => '1234567'], 'password'],
            'password over 72 bytes' => [['password' => str_repeat('é', 37)], 'password'],
            'password with a null byte' => [['password' => "abcdefgh\0x"], 'password'],
            'missing roles' => [['roles' => null], 'roles'],
            'no roles' => [['roles' => []], 'roles'],
            'unknown role' => [['roles' => ['astronaut']], 'roles.0'],
        ];
    }

    /**
     * Invalid details are refused when editing a user.
     *
     * @param  array<string, mixed>  $changes
     */
    #[TestWith([['email' => 'taken@example.com'], 'email'])]
    #[TestWith([['password' => '1234567'], 'password'])]
    #[TestWith([['password' => '1234567890123456789012345678901234567890123456789012345678901234567890123'], 'password'])]
    #[TestWith([['password' => "abcdefgh\0x"], 'password'])]
    #[TestWith([['roles' => []], 'roles'])]
    #[TestWith([['is_active' => 'maybe'], 'is_active'])]
    public function test_update_rejects_invalid_values(array $changes, string $field): void
    {
        $user = User::factory()->create()->assignRole('sales-rep');
        $this->actingAs($this->admin(['email' => 'taken@example.com']), 'sanctum');

        $this->putJson('/api/v1/users/'.$user->id, $changes)
            ->assertUnprocessable()
            ->assertJsonStructure(['error' => ['errors' => [$field]]]);
    }

    /**
     * Saving the edit form without touching the email is not a duplicate.
     */
    public function test_user_can_be_saved_with_the_same_email(): void
    {
        $user = User::factory()->create()->assignRole('sales-rep');
        $this->actingAs($this->admin(), 'sanctum');

        $this->putJson('/api/v1/users/'.$user->id, ['name' => 'Renamed', 'email' => $user->email, 'roles' => ['manager']])
            ->assertOk()
            ->assertJsonPath('data.name', 'Renamed')
            ->assertJsonPath('data.roles', ['manager']);
    }

    /**
     * An Admin can switch a user off and on again.
     */
    public function test_admin_deactivates_and_reactivates_a_user(): void
    {
        $user = User::factory()->create()->assignRole('sales-rep');
        $this->actingAs($this->admin(), 'sanctum');

        foreach ([false, true] as $isActive) {
            $this->putJson('/api/v1/users/'.$user->id, ['is_active' => $isActive])
                ->assertOk()
                ->assertJsonPath('data.is_active', $isActive);
            $this->assertSame($isActive, $user->fresh()->is_active);
        }
    }

    /**
     * Breaking the last-Admin rule is a conflict with its own error code.
     */
    public function test_last_active_admin_gets_a_conflict(): void
    {
        $admin = $this->admin();
        $this->actingAs($admin, 'sanctum');

        $this->putJson('/api/v1/users/'.$admin->id, ['is_active' => false])
            ->assertConflict()
            ->assertJsonPath('error.code', 'user.last_admin')
            ->assertJsonPath('error.message', 'The last active Admin cannot be deactivated or lose the Admin role.');

        $this->assertTrue($admin->fresh()->is_active);
    }

    /**
     * Users are deactivated, never deleted.
     */
    public function test_users_cannot_be_deleted(): void
    {
        $user = User::factory()->create();
        $this->actingAs($this->admin(), 'sanctum');

        $this->deleteJson('/api/v1/users/'.$user->id)->assertMethodNotAllowed();

        $this->assertModelExists($user);
    }

    /**
     * An unknown user is a 404.
     */
    public function test_unknown_user_is_not_found(): void
    {
        $this->actingAs($this->admin(), 'sanctum');

        $this->getJson('/api/v1/users/999999')->assertNotFound()->assertJsonPath('error.code', 'http.not_found');
    }

    /**
     * Someone signed in with the old password is signed out by a reset.
     */
    public function test_password_reset_ends_an_open_browser_session(): void
    {
        $user = User::factory()->create()->assignRole('sales-rep');
        $this->withHeader('Origin', 'http://localhost');
        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'password'])->assertOk();
        $this->getJson('/api/user')->assertOk();

        app(UserManagementService::class)->update($user, ['password' => 'new-password']);
        $this->app['auth']->forgetGuards();

        $this->getJson('/api/user')->assertUnauthorized();
    }

    /**
     * Creates an active Admin.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function admin(array $attributes = []): User
    {
        return User::factory()->create($attributes)->assignRole('admin');
    }

    /**
     * Valid details for a new user.
     *
     * @return array{name: string, email: string, password: string, roles: list<string>}
     */
    private function validUser(): array
    {
        return [
            'name' => 'Mona',
            'email' => 'mona@example.com',
            'password' => 'first-password',
            'roles' => ['sales-rep'],
        ];
    }
}
