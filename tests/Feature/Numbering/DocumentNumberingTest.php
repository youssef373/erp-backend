<?php

namespace Tests\Feature\Numbering;

use App\Exceptions\DocumentNumberImmutable;
use App\Exceptions\InvalidTransition;
use App\Services\DocumentNumberGenerator;
use App\Services\LifecycleEngine;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;
use Tests\Support\Lifecycle\TestDocumentStatus;
use Tests\Support\Numbering\CreatesNumberedDocumentTables;
use Tests\Support\Numbering\NumberedPurchaseOrder;
use Tests\Support\Numbering\NumberedSalesOrder;
use Tests\TestCase;

/**
 * Feature tests for gapless sequential document numbering per type and year.
 *
 * A document gets its number the first time it enters a non-editable state,
 * so an editable document that is deleted never consumes a number, and a
 * numbered document can never be deleted.
 */
class DocumentNumberingTest extends TestCase
{
    use CreatesNumberedDocumentTables;

    /**
     * Creates a Draft and moves it to the given state through the lifecycle engine.
     */
    private function issue(string $supplier, TestDocumentStatus $to = TestDocumentStatus::PendingApproval): NumberedPurchaseOrder
    {
        $document = NumberedPurchaseOrder::create(['supplier' => $supplier]);

        app(LifecycleEngine::class)->transition($document, $to);

        return $document;
    }

    /**
     * A new Draft has no number and does not touch the sequence.
     */
    public function test_a_new_draft_has_no_number_and_does_not_advance_the_sequence(): void
    {
        $draft = NumberedPurchaseOrder::create(['supplier' => 'Acme']);

        $this->assertNull($draft->document_number);
        $this->assertNull($draft->fresh()->document_number);
        $this->assertDatabaseCount('document_sequences', 0);
    }

    /**
     * Moving into a state that still allows editing does not assign a number.
     */
    public function test_moving_into_an_editable_state_does_not_assign_a_number(): void
    {
        $sent = $this->issue('Acme', TestDocumentStatus::Sent);

        $this->assertNull($sent->document_number);
        $this->assertNull($sent->fresh()->document_number);
        $this->assertDatabaseCount('document_sequences', 0);
    }

    /**
     * The number is assigned on the first move into a non-editable state and never changes afterwards.
     */
    public function test_number_is_assigned_when_the_document_is_locked_and_kept_afterwards(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 6, 15, 10, 0, 0));

        try {
            $document = $this->issue('Acme', TestDocumentStatus::Sent);
            app(LifecycleEngine::class)->transition($document, TestDocumentStatus::Confirmed);

            $this->assertSame('PO-2026-0001', $document->document_number);
            $this->assertSame('PO-2026-0001', $document->fresh()->document_number);

            app(LifecycleEngine::class)->transition($document, TestDocumentStatus::Cancelled);

            $this->assertSame('PO-2026-0001', $document->fresh()->document_number);
        } finally {
            Carbon::setTestNow();
        }
    }

    /**
     * A document sent back to Draft keeps its number and does not take a second one.
     */
    public function test_document_returned_to_draft_keeps_its_number(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 6, 15, 10, 0, 0));

        try {
            $document = $this->issue('Acme');
            app(LifecycleEngine::class)->transition($document, TestDocumentStatus::Draft);
            app(LifecycleEngine::class)->transition($document, TestDocumentStatus::PendingApproval);

            $next = $this->issue('Globex');

            $this->assertSame('PO-2026-0001', $document->fresh()->document_number);
            $this->assertSame('PO-2026-0002', $next->document_number);
        } finally {
            Carbon::setTestNow();
        }
    }

    /**
     * Deleting a Draft leaves no gap because it never had a number.
     */
    public function test_deleting_a_draft_leaves_no_gap(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 6, 15, 10, 0, 0));

        try {
            $discarded = NumberedPurchaseOrder::create(['supplier' => 'Discarded']);
            $kept = NumberedPurchaseOrder::create(['supplier' => 'Kept']);

            $discarded->delete();
            app(LifecycleEngine::class)->transition($kept, TestDocumentStatus::PendingApproval);

            $this->assertSame('PO-2026-0001', $kept->document_number);
        } finally {
            Carbon::setTestNow();
        }
    }

    /**
     * Deleting a document in an editable state such as Sent leaves no gap because it has no number yet.
     */
    public function test_deleting_an_editable_document_leaves_no_gap(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 6, 15, 10, 0, 0));

        try {
            $this->issue('Discarded', TestDocumentStatus::Sent)->delete();

            $this->assertSame('PO-2026-0001', $this->issue('Kept')->document_number);
        } finally {
            Carbon::setTestNow();
        }
    }

    /**
     * A numbered document returned to an editable Draft still cannot be deleted.
     */
    public function test_numbered_document_returned_to_draft_cannot_be_deleted(): void
    {
        $document = $this->issue('Acme');
        app(LifecycleEngine::class)->transition($document, TestDocumentStatus::Draft);

        try {
            $document->delete();
            $this->fail('Expected deleting a numbered document to be refused.');
        } catch (DocumentNumberImmutable) {
            $this->assertDatabaseHas('numbered_purchase_orders', ['id' => $document->id]);
        }
    }

    /**
     * Numbers follow the order in which documents are locked, not the order they were created.
     */
    public function test_numbers_follow_the_order_documents_are_locked(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 6, 15, 10, 0, 0));

        try {
            $createdFirst = NumberedPurchaseOrder::create(['supplier' => 'First']);
            $createdSecond = NumberedPurchaseOrder::create(['supplier' => 'Second']);

            app(LifecycleEngine::class)->transition($createdSecond, TestDocumentStatus::PendingApproval);
            app(LifecycleEngine::class)->transition($createdFirst, TestDocumentStatus::PendingApproval);

            $this->assertSame('PO-2026-0001', $createdSecond->document_number);
            $this->assertSame('PO-2026-0002', $createdFirst->document_number);
        } finally {
            Carbon::setTestNow();
        }
    }

    /**
     * Numbers follow {PREFIX}-{YEAR}-{0001} with one independent sequence per document type.
     */
    public function test_assigns_sequential_numbers_per_type_and_year(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 6, 15, 10, 0, 0));

        try {
            $po1 = $this->issue('Acme');
            $po2 = $this->issue('Globex');
            $so1 = NumberedSalesOrder::create(['customer' => 'Initech']);
            app(LifecycleEngine::class)->transition($so1, TestDocumentStatus::PendingApproval);

            $this->assertSame('PO-2026-0001', $po1->document_number);
            $this->assertSame('PO-2026-0002', $po2->document_number);
            $this->assertSame('SO-2026-0001', $so1->document_number);
        } finally {
            Carbon::setTestNow();
        }
    }

    /**
     * The sequence restarts at 0001 when a new calendar year begins, using the year the document was locked.
     */
    public function test_sequence_restarts_at_0001_in_a_new_year(): void
    {
        try {
            Carbon::setTestNow(Carbon::create(2026, 12, 31, 23, 59, 59));
            $lastOf2026 = $this->issue('Acme');

            Carbon::setTestNow(Carbon::create(2027, 1, 1, 0, 0, 0));
            $firstOf2027 = $this->issue('Acme');

            $this->assertSame('PO-2026-0001', $lastOf2026->document_number);
            $this->assertSame('PO-2027-0001', $firstOf2027->document_number);
        } finally {
            Carbon::setTestNow();
        }
    }

    /**
     * A transition rolled back by its surrounding transaction leaves no gap in the sequence.
     */
    public function test_rolled_back_transition_leaves_no_gap(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 6, 15, 10, 0, 0));

        try {
            $draft = NumberedPurchaseOrder::create(['supplier' => 'Rolled Back']);

            try {
                DB::transaction(function () use ($draft): void {
                    app(LifecycleEngine::class)->transition($draft, TestDocumentStatus::PendingApproval);

                    throw new RuntimeException('Simulated failure after the transition');
                });
            } catch (RuntimeException) {
                // Expected rollback.
            }

            $this->assertNull($draft->fresh()->document_number);

            $issued = $this->issue('Valid');

            $this->assertSame('PO-2026-0001', $issued->document_number);
        } finally {
            Carbon::setTestNow();
        }
    }

    /**
     * A document cancelled straight from Draft still gets a number, so it can never vanish unnoticed.
     */
    public function test_cancelled_document_keeps_its_number_and_next_document_increments(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 6, 15, 10, 0, 0));

        try {
            $first = $this->issue('Acme', TestDocumentStatus::Cancelled);
            $second = $this->issue('Globex');

            $this->assertSame('PO-2026-0001', $first->fresh()->document_number);
            $this->assertSame('PO-2026-0002', $second->document_number);
        } finally {
            Carbon::setTestNow();
        }
    }

    /**
     * A document cannot be created with a number already filled in, and the sequence stays untouched.
     */
    public function test_preassigned_number_is_rejected_at_creation(): void
    {
        try {
            NumberedPurchaseOrder::create(['document_number' => 'legacy-ref-42']);
            $this->fail('Expected preassigned number to be rejected.');
        } catch (DocumentNumberImmutable) {
            $this->assertDatabaseCount('document_sequences', 0);
            $this->assertDatabaseCount('numbered_purchase_orders', 0);
        }
    }

    /**
     * Copying a numbered document into a new Draft leaves the copy without a number.
     */
    public function test_replicated_numbered_document_starts_without_a_number(): void
    {
        $original = $this->issue('Acme');

        $copy = $original->replicate();
        $copy->status = TestDocumentStatus::Draft;
        $copy->save();

        $this->assertNull($copy->fresh()->document_number);
        $this->assertNotNull($original->fresh()->document_number);
    }

    /**
     * A number cannot be typed into a Draft by hand; only locking the document assigns it.
     */
    public function test_number_cannot_be_set_by_hand_on_a_draft(): void
    {
        $draft = NumberedPurchaseOrder::create(['supplier' => 'Acme']);

        $this->expectException(DocumentNumberImmutable::class);

        $draft->update(['document_number' => 'PO-2026-9999']);
    }

    /**
     * Once assigned, document_number cannot be changed.
     */
    public function test_document_number_cannot_be_changed_after_it_is_assigned(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 6, 15, 10, 0, 0));

        try {
            $document = $this->issue('Acme');

            $this->expectException(DocumentNumberImmutable::class);

            $document->update(['document_number' => 'PO-2026-9999']);
        } finally {
            Carbon::setTestNow();
        }
    }

    /**
     * A failed creation never touches the sequence.
     */
    public function test_failed_creation_does_not_touch_the_sequence(): void
    {
        try {
            NumberedPurchaseOrder::create(['status' => TestDocumentStatus::Confirmed]);
            $this->fail('Expected invalid initial status to be rejected.');
        } catch (InvalidTransition) {
            $this->assertDatabaseCount('document_sequences', 0);
        }
    }

    /**
     * The generator refuses to run outside a transaction, where a later failure would burn the number.
     */
    public function test_generator_refuses_to_run_outside_a_transaction(): void
    {
        try {
            app(DocumentNumberGenerator::class)->next('PO');
            $this->fail('Expected the generator to refuse to run outside a transaction.');
        } catch (LogicException) {
            $this->assertDatabaseCount('document_sequences', 0);
        }
    }

    /**
     * Sequences beyond 9999 expand naturally without truncation.
     */
    public function test_formats_numbers_beyond_9999_without_truncation(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 6, 15, 10, 0, 0));

        try {
            DB::table('document_sequences')->insert([
                'document_type' => 'PO',
                'year' => 2026,
                'last_number' => 9999,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $document = $this->issue('Acme');

            $this->assertSame('PO-2026-10000', $document->document_number);
        } finally {
            Carbon::setTestNow();
        }
    }
}
