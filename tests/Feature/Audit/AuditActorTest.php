<?php

namespace Tests\Feature\Audit;

use App\Models\User;
use App\Services\AuditActor;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\JobProcessing;
use Mockery;
use RuntimeException;
use Tests\TestCase;

/**
 * Feature tests for deciding which user an audit entry records.
 */
class AuditActorTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Current is the logged in user outside a scope.
     */
    public function test_current_is_the_logged_in_user_outside_a_scope(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $this->assertTrue($this->actor()->current()->is($user));
    }

    /**
     * Current is null with nobody logged in.
     */
    public function test_current_is_null_with_nobody_logged_in(): void
    {
        $this->assertNull($this->actor()->current());
    }

    /**
     * Scope wins over logged in user.
     */
    public function test_scope_wins_over_logged_in_user(): void
    {
        [$loggedIn, $scoped] = User::factory()->count(2)->create();
        $this->actingAs($loggedIn);

        $current = $this->actor()->actingAs($scoped, fn () => $this->actor()->current());

        $this->assertTrue($current->is($scoped));
    }

    /**
     * Null scope records system even when logged in.
     */
    public function test_null_scope_records_system_even_when_logged_in(): void
    {
        $this->actingAs(User::factory()->create());

        $this->assertNull($this->actor()->actingAs(null, fn () => $this->actor()->current()));
    }

    /**
     * Scope is restored after exception.
     */
    public function test_scope_is_restored_after_exception(): void
    {
        [$loggedIn, $scoped] = User::factory()->count(2)->create();
        $this->actingAs($loggedIn);

        try {
            $this->actor()->actingAs($scoped, fn () => throw new RuntimeException('boom'));
        } catch (RuntimeException) {
        }

        $this->assertTrue($this->actor()->current()->is($loggedIn));
    }

    /**
     * Nested scopes restore the outer actor.
     */
    public function test_nested_scopes_restore_the_outer_actor(): void
    {
        [$loggedIn, $outer, $inner] = User::factory()->count(3)->create();
        $this->actingAs($loggedIn);
        $seen = [];

        $this->actor()->actingAs($outer, function () use ($inner, &$seen): void {
            $this->actor()->actingAs($inner, function () use (&$seen): void {
                $seen[] = $this->actor()->current()->id;
            });
            $seen[] = $this->actor()->current()->id;
        });
        $seen[] = $this->actor()->current()->id;

        $this->assertSame([$inner->id, $outer->id, $loggedIn->id], $seen);
    }

    /**
     * A queue worker job does not inherit the user a previous job logged in.
     */
    public function test_worker_job_does_not_inherit_a_previous_jobs_user(): void
    {
        $this->actingAs(User::factory()->create());

        event(new JobProcessing('redis', Mockery::mock(Job::class)->shouldIgnoreMissing()));

        $this->assertNull($this->actor()->current());
    }

    /**
     * An inline (sync) job keeps the user of the request that runs it.
     */
    public function test_sync_job_keeps_the_request_user(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        event(new JobProcessing('sync', Mockery::mock(Job::class)->shouldIgnoreMissing()));

        $this->assertTrue($this->actor()->current()->is($user));
    }

    /**
     * Acting as returns the callback result.
     */
    public function test_acting_as_returns_the_callback_result(): void
    {
        $this->assertSame('done', $this->actor()->actingAs(null, fn () => 'done'));
    }

    /**
     * The container's audit actor.
     */
    private function actor(): AuditActor
    {
        return app(AuditActor::class);
    }
}
