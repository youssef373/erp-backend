<?php

namespace Tests\Feature\Users;

use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Proves that a role cannot be deleted and given to a user at the same time
 * under MySQL row locking.
 *
 * Each test holds one side open in an uncommitted transaction, runs the other
 * side in a second PHP process, and then commits.
 *
 * Skipped on SQLite. Run locally against MySQL with:
 * docker compose exec -e DB_CONNECTION=mysql -e DB_HOST=mysql -e DB_DATABASE=erp_laravel_test backend php artisan test tests/Feature/Users/MySqlRoleDeletionTest.php
 */
class MySqlRoleDeletionTest extends TestCase
{
    use DatabaseMigrations;

    /**
     * Skips the whole class unless the connection is MySQL.
     */
    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Needs MySQL.');
        }

        $this->seed(RolesAndPermissionsSeeder::class);
    }

    /**
     * A role that is being given to a user is not deleted from under them.
     */
    public function test_role_being_assigned_cannot_be_deleted(): void
    {
        $role = Role::create(['name' => 'inventory-clerk', 'guard_name' => 'web']);
        $admin = User::factory()->create()->assignRole('admin');
        $user = User::factory()->create();

        DB::beginTransaction();
        $user->assignRole($role);

        $worker = $this->startWorker(sprintf(
            <<<'PHP'
Illuminate\Support\Facades\Auth::setUser(App\Models\User::findOrFail(%d));
$role = Spatie\Permission\Models\Role::findById(%d, 'web');
echo "ready\n";
echo $app->call([new App\Http\Controllers\Api\V1\RoleController, 'destroy'], ['role' => $role])->getStatusCode();
PHP,
            $admin->id,
            $role->id,
        ));

        DB::commit();

        $this->assertSame('409', $this->workerOutput($worker));
        $this->assertTrue($user->fresh()->hasRole('inventory-clerk'));
    }

    /**
     * A user given a role that is being deleted gets a validation error and is
     * not created.
     */
    public function test_role_being_deleted_cannot_be_assigned(): void
    {
        $role = Role::create(['name' => 'inventory-clerk', 'guard_name' => 'web']);

        DB::beginTransaction();
        Role::query()->whereKey($role->id)->lockForUpdate()->firstOrFail()->delete();

        $worker = $this->startWorker(<<<'PHP'
echo "ready\n";
try {
    $app->make(App\Services\UserManagementService::class)->create([
        'name' => 'Mona', 'email' => 'mona@example.com', 'password' => 'first-password', 'roles' => ['inventory-clerk'],
    ]);
    echo 'created';
} catch (Illuminate\Validation\ValidationException) {
    echo 'refused';
}
PHP);

        DB::commit();

        $this->assertSame('refused', $this->workerOutput($worker));
        $this->assertSame(0, User::query()->count());
    }

    /**
     * Starts a second PHP process running the code, and gives it time to reach
     * the row this test holds locked.
     */
    private function startWorker(string $code): Process
    {
        $bootstrap = <<<'PHP'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

PHP;

        $worker = new Process(['php', '-r', $bootstrap.$code], base_path(), null, null, 60);
        $worker->start();
        $worker->waitUntil(fn (string $type, string $output) => str_contains($output, 'ready'));

        usleep(1_000_000);

        return $worker;
    }

    /**
     * Waits for the worker to finish and returns what it printed after "ready".
     */
    private function workerOutput(Process $worker): string
    {
        $worker->wait();

        $this->assertTrue($worker->isSuccessful(), $worker->getErrorOutput().$worker->getOutput());

        return trim(str_replace('ready', '', $worker->getOutput()));
    }
}
