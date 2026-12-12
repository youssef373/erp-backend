<?php

namespace App\Services;

use App\Models\User;
use Closure;
use Illuminate\Support\Facades\Auth;

/**
 * Decides which user an audit entry records.
 *
 * Inside an actingAs() scope the scoped user is recorded, and a null scope
 * records a system action. Outside any scope the logged-in user is recorded,
 * or null when nobody is logged in. Bound as a scoped instance, so the scope is
 * reset for every request and every queued job; AppServiceProvider also logs
 * out any user left over before each queue worker job.
 */
final class AuditActor
{
    /**
     * Whether an actingAs() scope is active.
     */
    private bool $scoped = false;

    /**
     * The scoped user; null inside a scope means a system action.
     */
    private ?User $user = null;

    /**
     * Runs the callback with the given user recorded as the actor.
     *
     * The previous actor is restored afterwards, even when the callback throws,
     * so scopes nest and never leak.
     *
     * @template TResult
     *
     * @param  User|null  $user  The user to record; null records a system action.
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    public function actingAs(?User $user, Closure $callback): mixed
    {
        [$previousScoped, $previousUser] = [$this->scoped, $this->user];
        [$this->scoped, $this->user] = [true, $user];

        try {
            return $callback();
        } finally {
            [$this->scoped, $this->user] = [$previousScoped, $previousUser];
        }
    }

    /**
     * The user to record right now, or null for a system action.
     */
    public function current(): ?User
    {
        if ($this->scoped) {
            return $this->user;
        }

        $user = Auth::user();

        return $user instanceof User ? $user : null;
    }
}
