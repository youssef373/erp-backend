<?php

namespace Tests\Feature\Api\V1;

use App\Exceptions\DocumentLocked;
use App\Exceptions\DocumentNumberImmutable;
use App\Exceptions\InvalidTransition;
use App\Models\DocumentAuditEntry;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\Support\Lifecycle\CreatesLifecycleTables;
use Tests\Support\Lifecycle\TestDocumentStatus;
use Tests\TestCase;

/**
 * Feature tests for BE-5 API conventions: consistent envelope, error mapping,
 * pagination, filtering and access control on versioned endpoints.
 */
class ApiConventionsTest extends TestCase
{
    use CreatesLifecycleTables;

    protected function setUp(): void
    {
        parent::setUp();

        // Test-only routes that throw exceptions, so we can verify the HTTP
        // status codes and error codes agreed in BE-5. The full /api/... paths
        // are used because the api prefix is applied by withRouting when
        // routes/api.php loads, not inside this test's setUp().
        Route::prefix('api/v1')->group(function () {
            Route::post('/__test/throw-invalid-transition', function () {
                throw InvalidTransition::between(
                    TestDocumentStatus::Draft,
                    TestDocumentStatus::Confirmed
                );
            })->middleware('auth:sanctum');

            Route::post('/__test/throw-document-locked', function () {
                throw DocumentLocked::forDeletion();
            })->middleware('auth:sanctum');

            Route::post('/__test/throw-document-number-immutable', function () {
                throw DocumentNumberImmutable::cannotPreassign();
            })->middleware('auth:sanctum');

            Route::post('/__test/throw-unexpected', function () {
                throw new RuntimeException('Secret internal detail.');
            })->middleware('auth:sanctum');

            Route::post('/__test/validate', function (Request $request) {
                $request->validate(['email' => 'required|email']);

                return response()->json(['ok' => true]);
            })->middleware('auth:sanctum');
        });

        // A future API version gets the same envelope as v1.
        Route::post('/api/v2/__test/throw-document-locked', function () {
            throw DocumentLocked::forDeletion();
        });

        // The same domain exception on unversioned routes, to prove the
        // versioned-API renderers leave other routes alone. /api/vendors starts
        // with "v" but is not a version prefix.
        Route::post('/api/__test/throw-document-locked', function () {
            throw DocumentLocked::forDeletion();
        });

        Route::post('/api/vendors/__test/throw-document-locked', function () {
            throw DocumentLocked::forDeletion();
        });
    }

    /**
     * Lets every user list the audit log. The real gate denies everyone until
     * roles exist.
     */
    private function allowAuditLog(): void
    {
        Gate::define('view-audit-log', fn (User $user): bool => true);
    }

    /**
     * Signs in a user who may list the audit log.
     */
    private function actingAsAuditViewer(): User
    {
        $this->allowAuditLog();

        return Sanctum::actingAs(User::factory()->create());
    }

    /**
     * Creates audit entries by building documents through the lifecycle.
     * Each document in Sent status adds two entries.
     */
    private function createSomeAuditEntries(int $documents = 3): void
    {
        for ($i = 0; $i < $documents; $i++) {
            $this->makeDocument(TestDocumentStatus::Sent);
        }
    }

    /**
     * Success responses use the consistent { data, error, meta } envelope.
     */
    public function test_success_uses_consistent_envelope(): void
    {
        $this->actingAsAuditViewer();
        $this->createSomeAuditEntries();

        $response = $this->getJson('/api/v1/audit-entries')->assertOk();

        $response->assertJsonStructure([
            'data',
            'error',
            'meta',
        ]);

        $this->assertNull($response->json('error'));
        $this->assertIsArray($response->json('data'));
        $this->assertSame(['current_page', 'last_page', 'per_page', 'total'], array_keys($response->json('meta')));
    }

    /**
     * Pagination returns the requested page size and full pagination meta.
     */
    public function test_pagination_meta_is_returned(): void
    {
        $this->actingAsAuditViewer();
        $this->createSomeAuditEntries(5);

        $response = $this->getJson('/api/v1/audit-entries?per_page=2')->assertOk();

        $this->assertCount(2, $response->json('data'));
        $this->assertSame(2, $response->json('meta.per_page'));
        $this->assertSame(1, $response->json('meta.current_page'));
        $this->assertSame(10, $response->json('meta.total'));
        $this->assertSame(5, $response->json('meta.last_page'));
    }

    /**
     * Without per_page the default page size is used.
     */
    public function test_default_page_size_is_used(): void
    {
        $this->actingAsAuditViewer();

        $this->getJson('/api/v1/audit-entries')
            ->assertOk()
            ->assertJsonPath('meta.per_page', 15);
    }

    /**
     * Entries are listed newest first.
     */
    public function test_entries_are_listed_newest_first(): void
    {
        $this->actingAsAuditViewer();
        $this->createSomeAuditEntries(2);

        $ids = array_column($this->getJson('/api/v1/audit-entries')->assertOk()->json('data'), 'id');

        $this->assertSame(DocumentAuditEntry::query()->orderByDesc('id')->pluck('id')->all(), $ids);
    }

    /**
     * The date range keeps only entries created on or between from and to.
     */
    public function test_date_range_filter_returns_only_entries_in_range(): void
    {
        $this->actingAsAuditViewer();

        $this->travelTo('2026-03-10 10:00:00');
        $this->createSomeAuditEntries(1);

        $this->travelTo('2026-06-15 10:00:00');
        $this->createSomeAuditEntries(1);
        $inRangeIds = DocumentAuditEntry::query()->whereDate('created_at', '2026-06-15')->orderByDesc('id')->pluck('id')->all();

        $this->travelTo('2026-09-20 10:00:00');
        $this->createSomeAuditEntries(1);

        $response = $this->getJson('/api/v1/audit-entries?from=2026-06-15&to=2026-06-15')->assertOk();

        $this->assertCount(2, $inRangeIds);
        $this->assertSame($inRangeIds, array_column($response->json('data'), 'id'));
        $this->assertSame(2, $response->json('meta.total'));
    }

    /**
     * Only an end date may be sent; it keeps entries up to that date.
     */
    public function test_to_filter_works_without_from(): void
    {
        $this->actingAsAuditViewer();

        $this->travelTo('2026-03-10 10:00:00');
        $this->createSomeAuditEntries(1);

        $this->travelTo('2026-09-20 10:00:00');
        $this->createSomeAuditEntries(1);

        $this->getJson('/api/v1/audit-entries?to=2026-03-31')
            ->assertOk()
            ->assertJsonPath('meta.total', 2);
    }

    /**
     * Invalid query parameters for the audit log.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function invalidAuditQueryProvider(): array
    {
        return [
            'per_page zero' => ['per_page=0', 'per_page'],
            'per_page negative' => ['per_page=-1', 'per_page'],
            'per_page above maximum' => ['per_page=101', 'per_page'],
            'per_page not a number' => ['per_page=abc', 'per_page'],
            'from not a date' => ['from=notadate', 'from'],
            'from as an array' => ['from[]=2026-01-01', 'from'],
            'to not a date' => ['to=2026-13-45', 'to'],
            'to before from' => ['from=2026-06-01&to=2026-05-01', 'to'],
        ];
    }

    /**
     * Invalid paging or date input is rejected with the 422 validation envelope.
     */
    #[DataProvider('invalidAuditQueryProvider')]
    public function test_invalid_audit_query_is_rejected(string $query, string $field): void
    {
        $this->actingAsAuditViewer();

        $response = $this->getJson('/api/v1/audit-entries?'.$query)
            ->assertStatus(422)
            ->assertJsonPath('data', null)
            ->assertJsonPath('error.code', 'validation.invalid');

        $this->assertArrayHasKey($field, $response->json('error.errors'));
    }

    /**
     * The audit log is closed to everyone by default, so a signed-in user
     * without access gets 403.
     */
    public function test_audit_log_is_forbidden_without_access(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/audit-entries')
            ->assertForbidden()
            ->assertJson([
                'data' => null,
                'error' => ['code' => 'auth.forbidden'],
                'meta' => null,
            ]);
    }

    /**
     * An unauthenticated request gets 401 in the envelope.
     */
    public function test_unauthenticated_request_renders_401_envelope(): void
    {
        $this->getJson('/api/v1/audit-entries')
            ->assertUnauthorized()
            ->assertJson([
                'data' => null,
                'error' => ['code' => 'auth.unauthenticated', 'message' => 'Unauthenticated.'],
                'meta' => null,
            ]);
    }

    /**
     * An unknown v1 path gets 404 in the envelope.
     */
    public function test_unknown_v1_route_renders_404_envelope(): void
    {
        $this->getJson('/api/v1/does-not-exist')
            ->assertNotFound()
            ->assertJson([
                'data' => null,
                'error' => ['code' => 'http.not_found', 'message' => 'Not Found.'],
                'meta' => null,
            ]);
    }

    /**
     * A wrong HTTP method on a v1 route gets 405 in the envelope.
     */
    public function test_wrong_method_renders_405_envelope(): void
    {
        $this->deleteJson('/api/v1/audit-entries')
            ->assertStatus(405)
            ->assertJsonPath('error.code', 'http.method_not_allowed');
    }

    /**
     * An unexpected error gets 500 in the envelope without leaking its message.
     */
    public function test_unexpected_error_renders_500_envelope_without_details(): void
    {
        config(['app.debug' => false]);
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/v1/__test/throw-unexpected')
            ->assertStatus(500)
            ->assertJson([
                'data' => null,
                'error' => ['code' => 'server.error', 'message' => 'Server Error.'],
                'meta' => null,
            ]);
    }

    /**
     * InvalidTransition renders HTTP 409 with a stable error code.
     */
    public function test_invalid_transition_renders_409_with_error_code(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/v1/__test/throw-invalid-transition')
            ->assertStatus(409)
            ->assertJson([
                'data' => null,
                'error' => [
                    'code' => 'document.invalid_transition',
                    'errors' => null,
                ],
                'meta' => null,
            ]);
    }

    /**
     * DocumentLocked renders HTTP 409 with a stable error code.
     */
    public function test_document_locked_renders_409_with_error_code(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/v1/__test/throw-document-locked')
            ->assertStatus(409)
            ->assertJson([
                'data' => null,
                'error' => [
                    'code' => 'document.locked',
                    'errors' => null,
                ],
                'meta' => null,
            ]);
    }

    /**
     * DocumentNumberImmutable renders HTTP 422 with a stable error code.
     */
    public function test_document_number_immutable_renders_422_with_error_code(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/v1/__test/throw-document-number-immutable')
            ->assertStatus(422)
            ->assertJson([
                'data' => null,
                'error' => [
                    'code' => 'document.number_immutable',
                    'errors' => null,
                ],
                'meta' => null,
            ]);
    }

    /**
     * Validation failures render HTTP 422 with field-level errors.
     */
    public function test_validation_failure_renders_422_with_field_errors(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $response = $this->postJson('/api/v1/__test/validate', []);
        $response
            ->assertStatus(422)
            ->assertJson([
                'data' => null,
                'error' => [
                    'code' => 'validation.invalid',
                ],
                'meta' => null,
            ])
            ->assertJsonStructure(['error' => ['code', 'message', 'errors']]);

        $this->assertArrayHasKey('email', $response->json('error.errors'));
    }

    /**
     * The unversioned login endpoint keeps Laravel's default validation shape,
     * which the SPA login form reads.
     */
    public function test_unversioned_login_keeps_default_validation_shape(): void
    {
        $this->postJson('/api/login', [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['email', 'password'])
            ->assertJsonMissingPath('error')
            ->assertJsonMissingPath('data');
    }

    /**
     * Any API version, not only v1, gets the envelope and stable error codes.
     */
    public function test_other_api_versions_use_the_envelope(): void
    {
        $this->postJson('/api/v2/__test/throw-document-locked')
            ->assertStatus(409)
            ->assertJson([
                'data' => null,
                'error' => ['code' => 'document.locked'],
                'meta' => null,
            ]);
    }

    /**
     * Unversioned API routes are not turned into the envelope.
     *
     * @return array<string, array{0: string}>
     */
    public static function unversionedRouteProvider(): array
    {
        return [
            'no version prefix' => ['/api/__test/throw-document-locked'],
            'path that only starts with v' => ['/api/vendors/__test/throw-document-locked'],
        ];
    }

    /**
     * Domain exceptions outside a versioned API use Laravel's default handling.
     */
    #[DataProvider('unversionedRouteProvider')]
    public function test_domain_exception_outside_versioned_api_uses_default_handling(string $path): void
    {
        $this->postJson($path)
            ->assertStatus(500)
            ->assertJsonMissingPath('error.code');
    }
}
