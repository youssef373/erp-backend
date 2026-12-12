<?php

namespace Tests\Feature\Audit;

use App\Http\Controllers\ShowDocumentHistory;
use App\Models\User;
use App\Services\LifecycleEngine;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Tests\Support\Lifecycle\CreatesLifecycleTables;
use Tests\Support\Lifecycle\TestDocumentStatus;
use Tests\TestCase;

/**
 * Feature tests for reading a document's audit trail through the API.
 */
class DocumentHistoryEndpointTest extends TestCase
{
    use CreatesLifecycleTables;

    /**
     * Registers a history route for the fixture document, wired the way real document routes will be.
     */
    protected function setUp(): void
    {
        parent::setUp();

        Route::get('/api/__test/documents/{document}/history', ShowDocumentHistory::class)
            ->defaults('documentType', 'test_document')
            ->middleware('auth:sanctum');
    }

    /**
     * History is returned oldest first.
     */
    public function test_history_is_returned_oldest_first(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $document = $this->makeDocument(TestDocumentStatus::Confirmed);

        $response = $this->getJson("/api/__test/documents/{$document->id}/history")->assertOk();

        $this->assertSame(['draft', 'sent', 'confirmed'], $response->json('data.*.to_status'));
        $this->assertSame([null, 'draft', 'sent'], $response->json('data.*.from_status'));
    }

    /**
     * Entry shape.
     */
    public function test_entry_shape(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $document = $this->makeDocument();

        $response = $this->getJson("/api/__test/documents/{$document->id}/history")
            ->assertOk()
            ->assertJsonStructure(['data' => [['id', 'from_status', 'to_status', 'user', 'created_at']]]);

        $this->assertSame(['id' => $user->id, 'name' => $user->name], $response->json('data.0.user'));
        $this->assertInstanceOf(CarbonImmutable::class, CarbonImmutable::createFromFormat(DATE_ATOM, $response->json('data.0.created_at')));
    }

    /**
     * System entries show null user.
     */
    public function test_system_entries_show_null_user(): void
    {
        $document = $this->makeDocument();
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        app(LifecycleEngine::class)->transition($document, TestDocumentStatus::Sent);

        $response = $this->getJson("/api/__test/documents/{$document->id}/history")->assertOk();

        $this->assertNull($response->json('data.0.user'));
        $this->assertSame($user->id, $response->json('data.1.user.id'));
    }

    /**
     * Requires authentication.
     */
    public function test_requires_authentication(): void
    {
        $document = $this->makeDocument();

        $this->getJson("/api/__test/documents/{$document->id}/history")->assertUnauthorized();
    }

    /**
     * Missing document returns 404.
     */
    public function test_missing_document_returns_404(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/__test/documents/999/history')->assertNotFound();
    }

    /**
     * Only this document's entries are listed.
     */
    public function test_only_this_documents_entries_are_listed(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $sent = $this->makeDocument(TestDocumentStatus::Sent);
        $draft = $this->makeDocument();

        $this->getJson("/api/__test/documents/{$sent->id}/history")->assertJsonCount(2, 'data');
        $this->getJson("/api/__test/documents/{$draft->id}/history")->assertJsonCount(1, 'data');
    }
}
