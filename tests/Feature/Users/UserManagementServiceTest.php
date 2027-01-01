<?php

namespace Tests\Feature\Users;

use App\Exceptions\LastActiveAdmin;
use App\Models\User;
use App\Services\UserManagementService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/**
 * Feature tests for the BE-8 user rules: creating and editing users, keeping
 * one active Admin, and signing users out.
 */
class UserManagementServiceTest extends TestCase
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
     * A new user is active, has the chosen roles, and gets a hashed password.
     */
    public function test_creates_an_active_user_with_roles_and_a_hashed_password(): void
    {
        $user = $this->service()->create([
            'name' => 'Mona',
            'email' => 'mona@example.com',
            'password' => 'first-password',
            'roles' => ['sales-rep', 'warehouse-keeper'],
        ]);

        $this->assertTrue($user->is_active);
        $this->assertTrue($user->fresh()->is_active);
        $this->assertEqualsCanonicalizing(['sales-rep', 'warehouse-keeper'], $user->fresh()->getRoleNames()->all());
        $this->assertTrue(Hash::check('first-password', $user->fresh()->password));
    }

    /**
     * The last active Admin cannot be deactivated or lose the role. A
     * deactivated Admin does not count, and nothing else in the request is saved.
     *
     * @param  array<string, mixed>  $changes
     */
    #[TestWith([['is_active' => false]])]
    #[TestWith([['roles' => ['manager']]])]
    public function test_last_active_admin_is_protected(array $changes): void
    {
        $admin = $this->admin();
        User::factory()->inactive()->create()->assignRole('admin');

        try {
            $this->service()->update($admin, ['name' => 'Changed', ...$changes]);
            $this->fail('The last active Admin was removed.');
        } catch (LastActiveAdmin) {
            $this->assertTrue($admin->fresh()->is_active);
            $this->assertTrue($admin->fresh()->hasRole('admin'));
            $this->assertNotSame('Changed', $admin->fresh()->name);
        }
    }

    /**
     * An Admin can be deactivated or demoted while another one is active.
     *
     * @param  array<string, mixed>  $changes
     */
    #[TestWith([['is_active' => false]])]
    #[TestWith([['roles' => ['manager']]])]
    public function test_admin_can_be_removed_while_another_is_active(array $changes): void
    {
        $this->admin();
        $leaving = $this->admin();

        $this->service()->update($leaving, $changes);

        $this->assertSame(1, User::role('admin')->where('is_active', true)->count());
    }

    /**
     * Changes that leave the last Admin active and in the role are accepted.
     */
    public function test_last_admin_can_still_be_edited_and_gain_roles(): void
    {
        $admin = $this->admin();

        $this->service()->update($admin, ['name' => 'Renamed', 'roles' => ['admin', 'manager'], 'is_active' => true]);

        $this->assertSame('Renamed', $admin->fresh()->name);
        $this->assertTrue($admin->fresh()->hasRole('admin'));
        $this->assertTrue($admin->fresh()->hasRole('manager'));
    }

    /**
     * Deactivating a user or resetting their password cancels their API tokens
     * and "remember me".
     *
     * @param  array<string, mixed>  $changes
     */
    #[TestWith([['is_active' => false]])]
    #[TestWith([['password' => 'new-password']])]
    public function test_deactivation_and_password_reset_cancel_tokens_and_remember_me(array $changes): void
    {
        $user = User::factory()->create()->assignRole('sales-rep');
        $user->createToken('test');
        $rememberToken = $user->remember_token;

        $this->service()->update($user, $changes);

        $this->assertSame(0, $user->tokens()->count());
        $this->assertNotSame($rememberToken, $user->fresh()->remember_token);
    }

    /**
     * A reset password replaces the old one.
     */
    public function test_password_reset_stores_the_new_password_hashed(): void
    {
        $user = User::factory()->create()->assignRole('sales-rep');

        $this->service()->update($user, ['password' => 'new-password']);

        $this->assertTrue(Hash::check('new-password', $user->fresh()->password));
    }

    /**
     * A password that looks like a hash is still a password, so it is hashed
     * like any other and the user can sign in with it.
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function test_password_that_looks_like_a_hash_is_hashed(bool $isNewUser): void
    {
        $password = Hash::make('something-else');

        $user = $isNewUser
            ? $this->service()->create(['name' => 'Mona', 'email' => 'mona@example.com', 'password' => $password, 'roles' => ['sales-rep']])
            : $this->service()->update(User::factory()->create()->assignRole('sales-rep'), ['password' => $password]);

        $this->assertTrue(Hash::check($password, $user->fresh()->password));
    }

    /**
     * A role can be deleted after the form check. The request then gets a
     * validation error and saves nothing.
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function test_role_deleted_after_the_form_check_is_a_validation_error(bool $isNewUser): void
    {
        $existing = User::factory()->create(['name' => 'Before'])->assignRole('sales-rep');

        try {
            $isNewUser
                ? $this->service()->create(['name' => 'Mona', 'email' => 'mona@example.com', 'password' => 'first-password', 'roles' => ['gone']])
                : $this->service()->update($existing, ['name' => 'After', 'roles' => ['gone']]);
            $this->fail('The missing role was accepted.');
        } catch (ValidationException $e) {
            $this->assertSame(['roles' => ['The selected roles is invalid.']], $e->errors());
        }

        $this->assertSame(1, User::query()->count());
        $this->assertSame('Before', $existing->fresh()->name);
        $this->assertSame(['sales-rep'], $existing->fresh()->getRoleNames()->all());
    }

    /**
     * Fields that were not sent keep their values, and the user stays signed in.
     */
    public function test_editing_only_the_name_changes_nothing_else(): void
    {
        $user = User::factory()->create()->assignRole('sales-rep');
        $user->createToken('test');
        $before = $user->fresh()->only(['email', 'password', 'remember_token', 'is_active']);

        $this->service()->update($user, ['name' => 'Renamed']);

        $this->assertSame('Renamed', $user->fresh()->name);
        $this->assertSame($before, $user->fresh()->only(['email', 'password', 'remember_token', 'is_active']));
        $this->assertSame(['sales-rep'], $user->fresh()->getRoleNames()->all());
        $this->assertSame(1, $user->tokens()->count());
    }

    /**
     * A deactivated user can be made active again.
     */
    public function test_user_can_be_reactivated(): void
    {
        $user = User::factory()->inactive()->create()->assignRole('sales-rep');

        $this->service()->update($user, ['is_active' => true]);

        $this->assertTrue($user->fresh()->is_active);
    }

    /**
     * Two requests can pass the form check with the same email at once, such as
     * a double click on Save. The second gets a normal validation error.
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function test_email_taken_after_the_form_check_is_a_validation_error(bool $isNewUser): void
    {
        User::factory()->create(['email' => 'taken@example.com']);
        $existing = User::factory()->create()->assignRole('sales-rep');

        try {
            $isNewUser
                ? $this->service()->create(['name' => 'Mona', 'email' => 'taken@example.com', 'password' => 'first-password', 'roles' => ['sales-rep']])
                : $this->service()->update($existing, ['email' => 'taken@example.com']);
            $this->fail('The duplicate email was accepted.');
        } catch (ValidationException $e) {
            $this->assertSame(['email' => ['The email has already been taken.']], $e->errors());
        }

        $this->assertSame(2, User::query()->count());
    }

    /**
     * The service under test.
     */
    private function service(): UserManagementService
    {
        return app(UserManagementService::class);
    }

    /**
     * Creates an active Admin.
     */
    private function admin(): User
    {
        return User::factory()->create()->assignRole('admin');
    }
}
