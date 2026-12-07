<?php

namespace App\Providers;

use App\Models\User;
use App\Services\AuditActor;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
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
