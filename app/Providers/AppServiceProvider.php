<?php

namespace App\Providers;

use App\Models\User;
use App\Services\AuditActor;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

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
