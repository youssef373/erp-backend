<?php

namespace Tests\Support\Numbering;

use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Test helper: creates the application tables and throwaway numbered document tables.
 */
trait CreatesNumberedDocumentTables
{
    /**
     * Runs application migrations, registers morph aliases, and creates numbered document fixture tables.
     */
    protected function setUpCreatesNumberedDocumentTables(): void
    {
        $migrator = app('migrator');

        if (! $migrator->repositoryExists()) {
            $migrator->getRepository()->createRepository();
        }

        $migrator->run(database_path('migrations'));

        Relation::morphMap([
            'numbered_purchase_order' => NumberedPurchaseOrder::class,
            'numbered_sales_order' => NumberedSalesOrder::class,
        ]);

        Schema::dropIfExists('numbered_purchase_orders');
        Schema::create('numbered_purchase_orders', function (Blueprint $table): void {
            $table->id();
            $table->string('document_number')->nullable()->unique();
            $table->string('status')->default('draft');
            $table->string('notes')->nullable();
            $table->string('supplier')->nullable();
            $table->timestamps();
        });

        Schema::dropIfExists('numbered_sales_orders');
        Schema::create('numbered_sales_orders', function (Blueprint $table): void {
            $table->id();
            $table->string('document_number')->nullable()->unique();
            $table->string('status')->default('draft');
            $table->string('notes')->nullable();
            $table->string('customer')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Drops the throwaway numbered document tables after each test.
     */
    protected function tearDownCreatesNumberedDocumentTables(): void
    {
        Schema::dropIfExists('numbered_purchase_orders');
        Schema::dropIfExists('numbered_sales_orders');
    }
}
