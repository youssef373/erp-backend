<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/**
 * Feature tests for BE-6 sign in and sign out.
 */
class AuthTest extends TestCase
{
    use RefreshDatabase;

    private string $email = 'user@example.com';

    private string $password = 'password123';

    /**
     * Creates an active user with the test credentials.
     */
    private function createActiveUser(): User
    {
        return User::factory()->create([
            'email' => $this->email,
            'password' => bcrypt($this->password),
            'is_active' => true,
        ]);
    }

    /**
     * Signs in with the test credentials and returns the response.
     */
    private function signIn(array $overrides = [])
    {
        return $this->postJson('/api/login', array_merge([
            'email' => $this->email,
            'password' => $this->password,
        ], $overrides));
    }

    /**
     * Valid credentials return the user with roles and permissions.
     */
    public function test_valid_credentials_authenticate_user(): void
    {
        $this->createActiveUser();

        $response = $this->signIn();

        $response->assertOk();

        $response->assertJsonStructure([
            'id',
            'name',
            'email',
            'roles',
            'permissions',
        ]);

        $this->assertSame($this->email, $response->json('email'));
        $this->assertSame([], $response->json('roles'));
        $this->assertSame([], $response->json('permissions'));

        $this->assertAuthenticated();
    }

    /**
     * Wrong password is refused without revealing which part was wrong.
     */
    public function test_wrong_credentials_return_generic_error(): void
    {
        $this->createActiveUser();

        $response = $this->signIn(['password' => 'wrong-password']);

        $response->assertStatus(422);

        $response->assertJson([
            'data' => null,
            'error' => [
                'code' => 'auth.invalid_credentials',
                'message' => 'These credentials do not match our records.',
            ],
            'meta' => null,
        ]);

        // The error carries no field-level errors, so the client cannot
        // tell whether the email or the password was wrong.
        $this->assertNull($response->json('error.errors'));
    }

    /**
     * A deactivated user cannot sign in.
     */
    public function test_deactivated_user_cannot_sign_in(): void
    {
        User::factory()->create([
            'email' => $this->email,
            'password' => bcrypt($this->password),
            'is_active' => false,
        ]);

        $response = $this->signIn();

        $response->assertStatus(403);

        $response->assertJson([
            'data' => null,
            'error' => [
                'code' => 'auth.account_deactivated',
                'message' => 'This account is deactivated.',
            ],
            'meta' => null,
        ]);

        $this->assertGuest();
    }

    /**
     * A user deactivated while holding a bearer token is refused everywhere.
     */
    #[TestWith(['GET', '/api/user'])]
    #[TestWith(['GET', '/api/v1/settings'])]
    #[TestWith(['GET', '/api/v1/roles'])]
    #[TestWith(['GET', '/api/v1/permissions'])]
    #[TestWith(['GET', '/api/v1/audit-entries'])]
    #[TestWith(['POST', '/api/broadcasting/auth'])]
    public function test_user_deactivated_after_sign_in_is_refused(string $method, string $url): void
    {
        $user = $this->createActiveUser();
        $token = $user->createToken('test')->plainTextToken;
        $user->update(['is_active' => false]);

        $this->withToken($token)
            ->json($method, $url)
            ->assertForbidden()
            ->assertJsonPath('error.code', 'auth.account_deactivated');
    }

    /**
     * A user deactivated during a cookie session is refused on the next request.
     */
    public function test_session_stops_working_when_user_is_deactivated(): void
    {
        $user = $this->createActiveUser();
        $this->actingAs($user, 'web')->getJson('/api/user')->assertOk();

        $user->update(['is_active' => false]);

        $this->getJson('/api/user')
            ->assertForbidden()
            ->assertJsonPath('error.code', 'auth.account_deactivated');
    }

    /**
     * Missing credentials are rejected by validation.
     */
    public function test_missing_credentials_are_rejected(): void
    {
        $this->postJson('/api/login', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email', 'password']);
    }

    /**
     * The logout endpoint requires authentication.
     */
    public function test_logout_requires_authentication(): void
    {
        $this->postJson('/api/logout')->assertUnauthorized();
    }

    /**
     * Signing out returns 204 for an authenticated user.
     */
    public function test_sign_out_returns_no_content_for_authenticated_user(): void
    {
        $user = $this->createActiveUser();

        Sanctum::actingAs($user);

        $this->postJson('/api/logout')->assertNoContent();
    }

    /**
     * The user endpoint returns the signed-in user with roles and permissions.
     */
    public function test_user_endpoint_returns_roles_and_permissions(): void
    {
        $user = $this->createActiveUser();

        Sanctum::actingAs($user);

        $response = $this->getJson('/api/user');

        $response->assertOk();

        $response->assertJsonStructure([
            'id',
            'name',
            'email',
            'roles',
            'permissions',
        ]);

        $this->assertSame($user->id, $response->json('id'));
        $this->assertSame([], $response->json('roles'));
        $this->assertSame([], $response->json('permissions'));
    }

    /**
     * The unauthenticated user endpoint is refused.
     */
    public function test_user_endpoint_requires_authentication(): void
    {
        $this->getJson('/api/user')->assertUnauthorized();
    }

    /**
     * Login is rate limited per email.
     */
    public function test_login_is_rate_limited(): void
    {
        $this->createActiveUser();

        for ($i = 0; $i < 5; $i++) {
            $this->signIn(['password' => 'wrong-password']);
        }

        $response = $this->signIn(['password' => 'wrong-password']);

        $response->assertStatus(429);
    }
}
