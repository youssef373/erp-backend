<?php

namespace Tests\Feature\Audit;

use App\Exceptions\InvalidTransition;
use App\Models\DocumentAuditEntry;
use App\Models\User;
use App\Services\AuditActor;
use App\Services\LifecycleEngine;
use App\Services\UserManagementService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Support\Lifecycle\CreatesLifecycleTables;
use Tests\Support\Lifecycle\TestDocument;
use Tests\Support\Lifecycle\TestDocumentLine;
use Tests\Support\Lifecycle\TestDocumentStatus;
use Tests\TestCase;

/**
 * Feature tests proving every creation and state change writes one audit entry, atomically.
 */
class AuditTrailRecordingTest extends TestCase
{
    use CreatesLifecycleTables;

    /**
     * Creation records entry with null from.
     */
    public function test_creation_records_entry_with_null_from(): void
    {
        $document = $this->makeDocument();

        $entry = DocumentAuditEntry::sole();
        $this->assertNull($entry->from_status);
        $this->assertSame('draft', $entry->to_status);
        $this->assertSame('test_document', $entry->auditable_type);
        $this->assertSame($document->id, $entry->auditable_id);
        $this->assertNotNull($entry->created_at);
    }

    /**
     * Transition records from and to.
     */
    public function test_transition_records_from_and_to(): void
    {
        $this->makeDocument(TestDocumentStatus::Sent);

        $this->assertSame([[null, 'draft'], ['draft', 'sent']], $this->recordedMoves());
    }

    /**
     * Multi word states are stored as backed values.
     */
    public function test_multi_word_states_are_stored_as_backed_values(): void
    {
        $document = $this->makeDocument(TestDocumentStatus::PendingApproval);

        $this->engine()->transition($document, TestDocumentStatus::Confirmed);

        $this->assertSame(
            [[null, 'draft'], ['draft', 'pending_approval'], ['pending_approval', 'confirmed']],
            $this->recordedMoves(),
        );
    }

    /**
     * Logged in user is recorded.
     */
    public function test_logged_in_user_is_recorded(): void
    {
        $user = User::factory()->create();
        $this->actingAs($user);

        $this->makeDocument(TestDocumentStatus::Sent);

        $this->assertSame([$user->id, $user->id], DocumentAuditEntry::orderBy('id')->pluck('user_id')->all());
    }

    /**
     * No user records system action.
     */
    public function test_no_user_records_system_action(): void
    {
        $this->makeDocument(TestDocumentStatus::Sent);

        $this->assertSame([null, null], DocumentAuditEntry::orderBy('id')->pluck('user_id')->all());
    }

    /**
     * Audit actor scope is recorded for creation and transition.
     */
    public function test_audit_actor_scope_is_recorded_for_creation_and_transition(): void
    {
        [$loggedIn, $scoped] = User::factory()->count(2)->create();
        $this->actingAs($loggedIn);

        app(AuditActor::class)->actingAs($scoped, fn () => $this->makeDocument(TestDocumentStatus::Sent));

        $this->assertSame([$scoped->id, $scoped->id], DocumentAuditEntry::orderBy('id')->pluck('user_id')->all());
    }

    /**
     * Refused transition writes no entry.
     */
    public function test_refused_transition_writes_no_entry(): void
    {
        $document = $this->makeDocument();

        $this->assertRefused(InvalidTransition::class, fn () => $this->engine()->transition($document, TestDocumentStatus::Confirmed));

        $this->assertSame(1, DocumentAuditEntry::count());
    }

    /**
     * Pending changes writes no entry.
     */
    public function test_pending_changes_writes_no_entry(): void
    {
        $document = $this->makeDocument();
        $document->supplier = 'Other';

        $this->assertRefused(InvalidTransition::class, fn () => $this->engine()->transition($document, TestDocumentStatus::Sent));

        $this->assertSame(1, DocumentAuditEntry::count());
    }

    /**
     * Failing entry rolls back the transition.
     */
    public function test_failing_entry_rolls_back_the_transition(): void
    {
        $document = $this->makeDocument();
        DocumentAuditEntry::creating(fn () => throw new RuntimeException('boom'));

        $this->assertRefused(RuntimeException::class, fn () => $this->engine()->transition($document, TestDocumentStatus::Sent));

        $this->assertSame(TestDocumentStatus::Draft, $document->fresh()->status);
        $this->assertSame(TestDocumentStatus::Draft, $document->status);
        $this->assertSame(1, DocumentAuditEntry::count());
    }

    /**
     * Failing entry rolls back the creation.
     */
    public function test_failing_entry_rolls_back_the_creation(): void
    {
        DocumentAuditEntry::creating(fn () => throw new RuntimeException('boom'));

        $this->assertRefused(RuntimeException::class, fn () => TestDocument::create(['supplier' => 'Acme']));

        $this->assertSame(0, TestDocument::count());
    }

    /**
     * Failed creation can be retried and is then really stored.
     */
    public function test_failed_creation_can_be_retried(): void
    {
        $failures = 1;
        DocumentAuditEntry::creating(function () use (&$failures): void {
            if ($failures-- > 0) {
                throw new RuntimeException('boom');
            }
        });
        $document = new TestDocument(['supplier' => 'Acme']);

        $this->assertRefused(RuntimeException::class, fn () => $document->save());
        $this->assertFalse($document->exists);

        $this->assertTrue($document->save());
        $this->assertSame(1, TestDocument::count());
        $this->assertSame(1, DocumentAuditEntry::count());
    }

    /**
     * Creation inside rolled back outer transaction leaves no entry.
     */
    public function test_creation_inside_rolled_back_outer_transaction_leaves_no_entry(): void
    {
        $this->assertRefused(RuntimeException::class, fn () => DB::transaction(function (): void {
            TestDocument::create(['supplier' => 'Acme']);

            throw new RuntimeException('outer failure');
        }));

        $this->assertSame(0, TestDocument::count());
        $this->assertSame(0, DocumentAuditEntry::count());
    }

    /**
     * Stale copy transitions from the stored state.
     */
    public function test_stale_copy_transitions_from_the_stored_state(): void
    {
        $fresh = $this->makeDocument();
        $stale = TestDocument::find($fresh->id);

        $this->engine()->transition($fresh, TestDocumentStatus::Sent);
        $this->engine()->transition($stale, TestDocumentStatus::Confirmed);

        $this->assertSame([[null, 'draft'], ['draft', 'sent'], ['sent', 'confirmed']], $this->recordedMoves());
    }

    /**
     * Document lines write no entries.
     */
    public function test_document_lines_write_no_entries(): void
    {
        $document = $this->makeDocument();

        TestDocumentLine::create(['test_document_id' => $document->id, 'quantity' => 1, 'unit_price' => 1]);

        $this->assertSame(1, DocumentAuditEntry::count());
    }

    /**
     * The recorded moves as [from, to] pairs, in id order.
     *
     * @return list<array{0: ?string, 1: string}>
     */
    private function recordedMoves(): array
    {
        return DocumentAuditEntry::orderBy('id')->get()
            ->map(fn (DocumentAuditEntry $entry): array => [$entry->from_status, $entry->to_status])
            ->all();
    }

    /**
     * The container's lifecycle engine.
     */
    private function engine(): LifecycleEngine
    {
        return app(LifecycleEngine::class);
    }

    /**
     * Deactivating a user keeps their name on the history they created.
     */
    public function test_deactivated_user_stays_on_the_history_they_created(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $author = User::factory()->create()->assignRole('sales-rep');
        $this->actingAs($author);
        $this->makeDocument();

        app(UserManagementService::class)->update($author, ['is_active' => false]);

        $this->assertTrue(DocumentAuditEntry::query()->sole()->user->is($author));
    }
}
