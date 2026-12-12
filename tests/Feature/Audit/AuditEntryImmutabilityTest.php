<?php

namespace Tests\Feature\Audit;

use App\Models\DocumentAuditEntry;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use LogicException;
use Tests\Support\Lifecycle\CreatesLifecycleTables;
use Tests\TestCase;

/**
 * Feature tests proving audit entries are append-only, both in the model and in the database.
 */
class AuditEntryImmutabilityTest extends TestCase
{
    use CreatesLifecycleTables;

    /**
     * Entry cannot be updated through the model.
     */
    public function test_entry_cannot_be_updated_through_the_model(): void
    {
        $entry = $this->makeEntry();

        $this->assertRefused(LogicException::class, fn () => $entry->update(['to_status' => 'sent']));

        $this->assertSame('draft', $entry->fresh()->to_status);
    }

    /**
     * Entry cannot be deleted through the model.
     */
    public function test_entry_cannot_be_deleted_through_the_model(): void
    {
        $entry = $this->makeEntry();
        $count = DocumentAuditEntry::count();

        $this->assertRefused(LogicException::class, fn () => $entry->delete());

        $this->assertSame($count, DocumentAuditEntry::count());
    }

    /**
     * Quiet writes are refused on entries.
     */
    public function test_quiet_writes_are_refused_on_entries(): void
    {
        $entry = $this->makeEntry();

        foreach ([
            fn () => $entry->saveQuietly(),
            fn () => $entry->updateQuietly(['to_status' => 'sent']),
            fn () => $entry->deleteQuietly(),
        ] as $write) {
            $this->assertRefused(LogicException::class, fn () => $write());
        }

        $this->assertSame('draft', $entry->fresh()->to_status);
    }

    /**
     * Database refuses raw update.
     */
    public function test_database_refuses_raw_update(): void
    {
        $this->makeEntry();

        $exception = $this->assertRefused(
            QueryException::class,
            fn () => DB::table('document_audit_entries')->update(['to_status' => 'sent']),
        );

        $this->assertStringContainsString('document_audit_entries is append-only', $exception->getMessage());
    }

    /**
     * Database refuses raw delete.
     */
    public function test_database_refuses_raw_delete(): void
    {
        $this->makeEntry();

        $exception = $this->assertRefused(
            QueryException::class,
            fn () => DB::table('document_audit_entries')->delete(),
        );

        $this->assertStringContainsString('document_audit_entries is append-only', $exception->getMessage());
    }

    /**
     * User with history cannot be hard deleted.
     */
    public function test_user_with_history_cannot_be_hard_deleted(): void
    {
        $user = User::factory()->create();
        $this->makeEntry(['user_id' => $user->id]);

        $this->assertRefused(QueryException::class, fn () => $user->delete());

        $this->assertModelExists($user);
    }

    /**
     * Creates an entry directly for a fresh Draft document.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function makeEntry(array $attributes = []): DocumentAuditEntry
    {
        return DocumentAuditEntry::create([
            'auditable_type' => 'test_document',
            'auditable_id' => $this->makeDocument()->id,
            'to_status' => 'draft',
            ...$attributes,
        ]);
    }
}
