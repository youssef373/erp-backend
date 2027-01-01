<?php

namespace Tests\Feature\Numbering;

use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\Support\Numbering\CreatesNumberedDocumentTables;
use Tests\Support\Numbering\NumberedPurchaseOrder;
use Tests\TestCase;

/**
 * Proves gapless concurrent document numbering under MySQL row locking.
 *
 * Skipped on SQLite. Run locally against MySQL with:
 * docker compose exec -e DB_CONNECTION=mysql -e DB_HOST=mysql -e DB_DATABASE=erp_laravel_test backend php artisan test tests/Feature/Numbering/MySqlDocumentNumberingTest.php
 */
class MySqlDocumentNumberingTest extends TestCase
{
    use CreatesNumberedDocumentTables;

    /**
     * Skips the whole class unless the connection is MySQL, and resets sequence state.
     */
    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'mysql') {
            $this->markTestSkipped('Needs MySQL.');
        }

        DB::table('document_sequences')->where('document_type', 'PO')->delete();
    }

    /**
     * Cleans up test sequence rows on MySQL after each test.
     */
    protected function tearDown(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::table('document_sequences')->where('document_type', 'PO')->delete();
        }

        parent::tearDown();
    }

    /**
     * Many parallel processes issuing the first documents of a brand-new sequence
     * all succeed and produce no gaps and no duplicates.
     *
     * Eight workers are enough to make several requests create the sequence row at
     * the same moment, which can deadlock on MySQL; the transition must retry and succeed.
     * Numbers are checked per year, so a run that crosses midnight on 31 December still passes.
     */
    public function test_mysql_concurrent_numbering_produces_no_gaps_duplicates_or_deadlocks(): void
    {
        $workerCount = 8;
        $perWorker = 10;
        $workerScript = sprintf(
            <<<'PHP'
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
Illuminate\Database\Eloquent\Relations\Relation::morphMap([
    'numbered_purchase_order' => Tests\Support\Numbering\NumberedPurchaseOrder::class,
]);
$engine = $app->make(App\Services\LifecycleEngine::class);
for ($i = 0; $i < %d; $i++) {
    $document = Tests\Support\Numbering\NumberedPurchaseOrder::create(['supplier' => 'Concurrent']);
    $engine->transition($document, Tests\Support\Lifecycle\TestDocumentStatus::PendingApproval);
}
PHP,
            $perWorker,
        );

        $workers = [];

        for ($i = 0; $i < $workerCount; $i++) {
            $workers[$i] = new Process(['php', '-r', $workerScript], base_path());
            $workers[$i]->start();
        }

        foreach ($workers as $index => $worker) {
            $worker->wait();

            $this->assertTrue($worker->isSuccessful(), sprintf('Worker %d failed: %s', $index, $worker->getErrorOutput()));
        }

        $numbersByYear = NumberedPurchaseOrder::query()
            ->pluck('document_number')
            ->groupBy(fn (string $number): string => explode('-', $number)[1]);

        $this->assertSame($perWorker * $workerCount, $numbersByYear->flatten()->count());

        foreach ($numbersByYear as $year => $numbers) {
            $sequence = $numbers
                ->map(fn (string $number): int => (int) explode('-', $number)[2])
                ->sort()
                ->values()
                ->all();

            $this->assertSame(range(1, count($sequence)), $sequence, "Numbers for {$year} have a gap or a duplicate.");
        }
    }
}
