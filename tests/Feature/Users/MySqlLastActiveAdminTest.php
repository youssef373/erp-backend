<?php

namespace Tests\Feature\Users;

use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * Proves that simultaneous requests cannot remove the last active Admin under
 * MySQL row locking.
 *
 * Skipped on SQLite. Run locally against MySQL with:
 * docker compose exec -e DB_CONNECTION=mysql -e DB_HOST=mysql -e DB_DATABASE=erp_laravel_test backend php artisan test tests/Feature/Users/MySqlLastActiveAdminTest.php
 */
class MySqlLastActiveAdminTest extends TestCase
{
    use DatabaseMigrations;

    /**
     * How many times the two requests are made to collide.
     */
    private const ROUNDS = 5;

    /**
     * Skips the whole class unless the connection is MySQL.
     */
    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Needs MySQL.');
        }
    }

    /**
     * Two Admins deactivated at the same moment: one succeeds, the other is
     * refused, and one active Admin is left.
     *
     * Each worker is a separate PHP process that deactivates one Admin every
     * time it is sent a start time, so both act at the same instant.
     */
    public function test_two_admins_deactivated_at_the_same_moment_leave_one_active(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $admins = User::factory()->count(2)->create()->each(fn (User $user) => $user->assignRole('admin'));

        $inputs = [];
        $workers = [];

        foreach ($admins as $index => $admin) {
            $inputs[$index] = new InputStream;
            $workers[$index] = new Process(['php', '-r', $this->workerScript($admin)], base_path(), null, $inputs[$index], 60);
            $workers[$index]->start();
        }

        $this->assertSame(['ready', 'ready'], $this->nextLines($workers, 1));

        for ($round = 1; $round <= self::ROUNDS; $round++) {
            User::query()->update(['is_active' => true]);
            $startAt = microtime(true) + 0.2;

            foreach ($inputs as $input) {
                $input->write($startAt."\n");
            }

            $outcomes = $this->nextLines($workers, $round + 1);
            sort($outcomes);

            $this->assertSame(['done', 'refused'], $outcomes, "Round {$round}");
            $this->assertSame(1, User::role('admin')->where('is_active', true)->count(), "Round {$round}");
        }

        foreach ($workers as $index => $worker) {
            $inputs[$index]->close();
            $worker->wait();

            $this->assertTrue($worker->isSuccessful(), $worker->getErrorOutput());
        }
    }

    /**
     * The code one worker runs: wait for each start time, then deactivate the Admin.
     */
    private function workerScript(User $admin): string
    {
        return sprintf(
            <<<'PHP'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$service = $app->make(App\Services\UserManagementService::class);
$admin = App\Models\User::findOrFail(%d);
echo "ready\n";
while (($startAt = fgets(STDIN)) !== false) {
    usleep(max(0, (int) (((float) $startAt - microtime(true)) * 1000000)));
    try {
        $service->update($admin, ['is_active' => false]);
        echo "done\n";
    } catch (App\Exceptions\LastActiveAdmin) {
        echo "refused\n";
    }
}
PHP,
            $admin->id,
        );
    }

    /**
     * Waits until every worker has printed the given line, and returns it.
     *
     * @param  array<int, Process>  $workers
     * @return list<string>
     */
    private function nextLines(array $workers, int $lineNumber): array
    {
        $deadline = microtime(true) + 30;

        do {
            usleep(5000);
            $lines = [];

            foreach ($workers as $worker) {
                $isRunning = $worker->isRunning();
                $output = $worker->getOutput();

                if (substr_count($output, "\n") >= $lineNumber) {
                    $lines[] = explode("\n", $output)[$lineNumber - 1];
                } elseif (! $isRunning) {
                    $this->fail('A worker stopped early: '.$worker->getErrorOutput().$output);
                }
            }
        } while (count($lines) < count($workers) && microtime(true) < $deadline);

        $this->assertCount(count($workers), $lines, 'A worker did not answer in time.');

        return $lines;
    }
}
