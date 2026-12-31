<?php

namespace App\Providers;

use App\Models\User;
use App\Services\AuditActor;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(AuditActor::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Relation::enforceMorphMap([
            'user' => User::class,
        ]);

        Event::listen(JobProcessing::class, $this->forgetUserBeforeWorkerJob(...));

        $this->defineGates();
        $this->defineRateLimiters();
    }

    /**
     * Defines the app's authorization gates.
     *
     * `view-audit-log` guards the system-wide audit log. It denies everyone until
     * a role system exists; then this gate is the one place to grant access.
     *
     * `view-business-settings` and `edit-business-settings` guard reading and
     * writing business configuration. Both deny until a role system exists.
     */
    private function defineGates(): void
    {
        Gate::define('view-audit-log', fn (User $user): bool => false);
        Gate::define('view-business-settings', fn (User $user): bool => false);
        Gate::define('edit-business-settings', fn (User $user): bool => false);
    }

    /**
     * Register rate limiters.
     *
     * The `login` limiter keys on the lowercased email so a brute-force
     * attempt against one account cannot be spread across IP addresses,
     * and an IP-based limit cannot lock out every user behind one NAT.
     */
    private function defineRateLimiters(): void
    {
        RateLimiter::for('login', function (Request $request): Limit {
            return Limit::perMinute(5)
                ->by(Str::lower($request->string('email')));
        });
    }

    /**
     * Logs out any user a previous job left on a long-running queue worker,
     * so audit entries never record another job's user.
     *
     * Inline (sync) jobs run inside the request that dispatched them and keep its user.
     */
    private function forgetUserBeforeWorkerJob(JobProcessing $event): void
    {
        if ($event->connectionName === 'sync') {
            return;
        }

        Auth::forgetGuards();
    }
}
