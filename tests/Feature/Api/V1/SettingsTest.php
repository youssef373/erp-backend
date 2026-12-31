<?php

namespace Tests\Feature\Api\V1;

use App\Models\BusinessSetting;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Laravel\Sanctum\Sanctum;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Lifecycle\CreatesLifecycleTables;
use Tests\TestCase;

/**
 * Feature tests for BE-1 business settings: typed key/value settings,
 * scoped to supplier or product, with pagination and filtering.
 */
class SettingsTest extends TestCase
{
    use CreatesLifecycleTables;

    /**
     * Lets any authenticated user read and write settings. The real gates
     * deny everyone until a role system exists.
     */
    private function allowSettings(): void
    {
        Gate::define('view-business-settings', fn (User $user): bool => true);
        Gate::define('edit-business-settings', fn (User $user): bool => true);
    }

    /**
     * Signs in a user who may read and write settings.
     */
    private function actingAsSettingsUser(): User
    {
        $this->allowSettings();

        return Sanctum::actingAs(User::factory()->create());
    }

    /**
     * Creates a global, a per-supplier and a per-product setting.
     */
    private function createSomeSettings(): array
    {
        $supplier = Supplier::factory()->create(['name' => 'Acme Corp']);
        $product = Product::factory()->create(['sku' => 'SKU-001', 'name' => 'Widget']);

        BusinessSetting::create([
            'key' => 'stock_count_threshold',
            'value' => '100',
            'type' => 'integer',
            'supplier_id' => null,
            'product_id' => null,
        ]);

        BusinessSetting::create([
            'key' => 'po_approval_limit',
            'value' => '5000',
            'type' => 'integer',
            'supplier_id' => $supplier->id,
            'product_id' => null,
        ]);

        BusinessSetting::create([
            'key' => 'tax_rate',
            'value' => '0.20',
            'type' => 'decimal',
            'supplier_id' => null,
            'product_id' => $product->id,
        ]);

        return ['supplier' => $supplier, 'product' => $product];
    }

    /**
     * Success responses use the consistent { data, error, meta } envelope.
     */
    public function test_success_uses_consistent_envelope(): void
    {
        $this->actingAsSettingsUser();
        $this->createSomeSettings();

        $response = $this->getJson('/api/v1/settings')->assertOk();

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
     * Lists all settings with pagination.
     */
    public function test_list_returns_all_settings(): void
    {
        $this->actingAsSettingsUser();
        $this->createSomeSettings();

        $response = $this->getJson('/api/v1/settings')->assertOk();

        $this->assertCount(3, $response->json('data'));
        $this->assertSame(3, $response->json('meta.total'));
    }

    /**
     * Pagination returns the requested page size and full pagination meta.
     */
    public function test_pagination_meta_is_returned(): void
    {
        $this->actingAsSettingsUser();
        $this->createSomeSettings();

        $response = $this->getJson('/api/v1/settings?per_page=2')->assertOk();

        $this->assertCount(2, $response->json('data'));
        $this->assertSame(2, $response->json('meta.per_page'));
        $this->assertSame(1, $response->json('meta.current_page'));
        $this->assertSame(2, $response->json('meta.last_page'));
        $this->assertSame(3, $response->json('meta.total'));
    }

    /**
     * Lists all settings when no scope is given.
     */
    public function test_list_without_scope_returns_all_settings(): void
    {
        $this->actingAsSettingsUser();
        $this->createSomeSettings();

        $response = $this->getJson('/api/v1/settings')->assertOk();

        $this->assertCount(3, $response->json('data'));
        $this->assertSame(3, $response->json('meta.total'));
    }

    /**
     * Lists only settings scoped to a given supplier.
     */
    public function test_list_scoped_to_supplier_returns_supplier_settings(): void
    {
        $this->actingAsSettingsUser();
        [$supplier] = [$this->createSomeSettings()['supplier']];

        $response = $this->getJson('/api/v1/settings?scope_type=supplier&scope_id='.$supplier->id)
            ->assertOk();

        $this->assertCount(1, $response->json('data'));
        $this->assertSame('po_approval_limit', $response->json('data.0.key'));
        $this->assertSame($supplier->id, $response->json('data.0.supplier_id'));
    }

    /**
     * Lists only settings scoped to a given product.
     */
    public function test_list_scoped_to_product_returns_product_settings(): void
    {
        $this->actingAsSettingsUser();
        [$product] = [$this->createSomeSettings()['product']];

        $response = $this->getJson('/api/v1/settings?scope_type=product&scope_id='.$product->id)
            ->assertOk();

        $this->assertCount(1, $response->json('data'));
        $this->assertSame('tax_rate', $response->json('data.0.key'));
        $this->assertSame($product->id, $response->json('data.0.product_id'));
    }

    /**
     * Returns a typed value cast back from its stored string form.
     */
    public function test_show_returns_typed_value(): void
    {
        $this->actingAsSettingsUser();
        $this->createSomeSettings();

        $response = $this->getJson('/api/v1/settings/stock_count_threshold')->assertOk();

        $this->assertSame('stock_count_threshold', $response->json('data.key'));
        $this->assertSame('integer', $response->json('data.type'));
        $this->assertSame(100, $response->json('data.typed_value'));
        $this->assertNull($response->json('data.supplier_id'));
        $this->assertNull($response->json('data.product_id'));
    }

    /**
     * Returns a per-supplier setting when supplier_id is given.
     */
    public function test_show_scoped_to_supplier_returns_supplier_setting(): void
    {
        $this->actingAsSettingsUser();
        $data = $this->createSomeSettings();

        $response = $this->getJson('/api/v1/settings/po_approval_limit?supplier_id='.$data['supplier']->id)
            ->assertOk();

        $this->assertSame('po_approval_limit', $response->json('data.key'));
        $this->assertSame(5000, $response->json('data.typed_value'));
        $this->assertSame($data['supplier']->id, $response->json('data.supplier_id'));
    }

    /**
     * Returns a per-product setting when product_id is given.
     */
    public function test_show_scoped_to_product_returns_product_setting(): void
    {
        $this->actingAsSettingsUser();
        $data = $this->createSomeSettings();

        $response = $this->getJson('/api/v1/settings/tax_rate?product_id='.$data['product']->id)
            ->assertOk();

        $this->assertSame('tax_rate', $response->json('data.key'));
        $this->assertSame(0.20, $response->json('data.typed_value'));
        $this->assertSame($data['product']->id, $response->json('data.product_id'));
    }

    /**
     * A setting that does not exist returns 404.
     */
    public function test_show_unknown_setting_returns_404(): void
    {
        $this->actingAsSettingsUser();

        $this->getJson('/api/v1/settings/does-not-exist')
            ->assertNotFound()
            ->assertJson([
                'data' => null,
                'error' => ['code' => 'setting.not_found'],
                'meta' => null,
            ]);
    }

    /**
     * Creates a new global setting.
     */
    public function test_update_creates_new_setting(): void
    {
        $this->actingAsSettingsUser();

        $this->putJson('/api/v1/settings/new_setting', [
            'value' => '42',
            'type' => 'integer',
        ])
            ->assertOk()
            ->assertJson([
                'data' => [
                    'key' => 'new_setting',
                    'value' => '42',
                    'type' => 'integer',
                    'typed_value' => 42,
                    'supplier_id' => null,
                    'product_id' => null,
                ],
            ]);

        $this->assertDatabaseHas('business_settings', [
            'key' => 'new_setting',
            'value' => '42',
            'type' => 'integer',
            'supplier_id' => null,
            'product_id' => null,
        ]);
    }

    /**
     * Creates a per-supplier setting.
     */
    public function test_update_creates_per_supplier_setting(): void
    {
        $this->actingAsSettingsUser();
        $supplier = Supplier::factory()->create();

        $this->putJson('/api/v1/settings/po_approval_limit', [
            'value' => '7500',
            'type' => 'integer',
            'supplier_id' => $supplier->id,
        ])
            ->assertOk()
            ->assertJsonPath('data.supplier_id', $supplier->id)
            ->assertJsonPath('data.typed_value', 7500);
    }

    /**
     * Creates a per-product setting.
     */
    public function test_update_creates_per_product_setting(): void
    {
        $this->actingAsSettingsUser();
        $product = Product::factory()->create();

        $this->putJson('/api/v1/settings/tax_rate', [
            'value' => '0.15',
            'type' => 'decimal',
            'product_id' => $product->id,
        ])
            ->assertOk()
            ->assertJsonPath('data.product_id', $product->id)
            ->assertJsonPath('data.typed_value', 0.15);
    }

    /**
     * Updates an existing setting.
     */
    public function test_update_updates_existing_setting(): void
    {
        $this->actingAsSettingsUser();
        $this->createSomeSettings();

        $this->putJson('/api/v1/settings/stock_count_threshold', [
            'value' => '200',
            'type' => 'integer',
        ])
            ->assertOk()
            ->assertJsonPath('data.typed_value', 200);

        $this->assertDatabaseHas('business_settings', [
            'key' => 'stock_count_threshold',
            'value' => '200',
            'type' => 'integer',
        ]);
    }

    /**
     * A setting cannot be scoped to both a supplier and a product.
     */
    public function test_update_cannot_scope_to_both_supplier_and_product(): void
    {
        $this->actingAsSettingsUser();

        $this->putJson('/api/v1/settings/test_setting', [
            'value' => '1',
            'type' => 'integer',
            'supplier_id' => 1,
            'product_id' => 2,
        ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'validation.invalid');
    }

    /**
     * Invalid type or missing fields are rejected by the form request.
     */
    public static function invalidSettingProvider(): array
    {
        return [
            'unknown type' => [
                ['value' => '1', 'type' => 'boolean_ish'],
                'type',
            ],
            'missing value' => [
                ['type' => 'integer'],
                'value',
            ],
            'missing type' => [
                ['value' => '1'],
                'type',
            ],
        ];
    }

    /**
     * Invalid input rejected by the form request gets 422 with field errors.
     */
    #[DataProvider('invalidSettingProvider')]
    public function test_update_invalid_input_is_rejected(array $body, string $field): void
    {
        $this->actingAsSettingsUser();

        $response = $this->putJson('/api/v1/settings/test_setting', $body)
            ->assertStatus(422)
            ->assertJsonPath('data', null)
            ->assertJsonPath('error.code', 'validation.invalid');

        $this->assertArrayHasKey($field, $response->json('error.errors'));
    }

    /**
     * A value that does not match the declared type is rejected by the service.
     */
    public function test_update_value_mismatching_type_is_rejected(): void
    {
        $this->actingAsSettingsUser();

        $this->putJson('/api/v1/settings/test_setting', [
            'value' => 'abc',
            'type' => 'integer',
        ])
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'setting.invalid_value');
    }

    /**
     * The settings list is closed to unauthenticated users.
     */
    public function test_unauthenticated_request_renders_401_envelope(): void
    {
        $this->getJson('/api/v1/settings')
            ->assertUnauthorized()
            ->assertJson([
                'data' => null,
                'error' => ['code' => 'auth.unauthenticated', 'message' => 'Unauthenticated.'],
                'meta' => null,
            ]);
    }

    /**
     * The settings list is forbidden without gate access.
     */
    public function test_settings_are_forbidden_without_access(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->getJson('/api/v1/settings')
            ->assertForbidden()
            ->assertJson([
                'data' => null,
                'error' => ['code' => 'auth.forbidden'],
                'meta' => null,
            ]);
    }

    /**
     * Invalid paging input is rejected.
     */
    public static function invalidListQueryProvider(): array
    {
        return [
            'per_page zero' => ['per_page=0'],
            'per_page above maximum' => ['per_page=101'],
            'invalid scope_type' => ['scope_type=invalid'],
        ];
    }

    /**
     * Invalid list query parameters are rejected with the 422 validation envelope.
     */
    #[DataProvider('invalidListQueryProvider')]
    public function test_invalid_list_query_is_rejected(string $query): void
    {
        $this->actingAsSettingsUser();

        $this->getJson('/api/v1/settings?'.$query)
            ->assertStatus(422)
            ->assertJsonPath('error.code', 'validation.invalid');
    }
}
