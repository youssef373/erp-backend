<?php

namespace Tests\Feature\Audit;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Proves the MySQL append-only triggers on document_audit_entries.
 *
 * Skipped on SQLite. Run locally against MySQL with:
 * docker compose exec -e DB_CONNECTION=mysql -e DB_HOST=mysql -e DB_DATABASE=erp_laravel_test backend php artisan test tests/Feature/Audit/MySqlAuditTriggerTest.php
 */
class MySqlAuditTriggerTest extends TestCase
{
    use RefreshDatabase;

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
     * MySQL refuses raw update.
     */
    public function test_mysql_refuses_raw_update(): void
    {
        $this->insertEntry();

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('document_audit_entries is append-only');

        DB::table('document_audit_entries')->update(['to_status' => 'sent']);
    }

    /**
     * MySQL refuses raw delete.
     */
    public function test_mysql_refuses_raw_delete(): void
    {
        $this->insertEntry();

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('document_audit_entries is append-only');

        DB::table('document_audit_entries')->delete();
    }

    /**
     * Inserts one raw entry to aim the refused statements at.
     */
    private function insertEntry(): void
    {
        DB::table('document_audit_entries')->insert([
            'auditable_type' => 'test_document',
            'auditable_id' => 1,
            'to_status' => 'draft',
            'created_at' => now(),
        ]);
    }
}
