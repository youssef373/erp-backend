<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\InvalidSettingValue;
use App\Http\ApiResponse;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ListBusinessSettingsRequest;
use App\Http\Requests\Api\V1\UpdateBusinessSettingRequest;
use App\Http\Resources\BusinessSettingResource;
use App\Models\BusinessSetting;
use App\Services\BusinessSettingsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Lists, reads and writes business settings.
 *
 * Settings are typed key/value pairs, optionally scoped to a supplier or a
 * product. Global settings (e.g. the stock count threshold) have no scope.
 * Per-supplier settings (e.g. the PO approval limit) scope to a supplier.
 * Per-product settings (e.g. the tax rate) scope to a product.
 */
class SettingsController extends Controller
{
    /**
     * List business settings, newest first.
     *
     * Optional `key` limits results to one setting key. Optional
     * `scope_type` (supplier|product) with `scope_id` limits results to that
     * scope; without a scope type, only global settings are returned.
     * `per_page` sets the page size (1 to 100, default 15).
     */
    public function index(ListBusinessSettingsRequest $request): JsonResponse
    {
        $query = BusinessSetting::query()->orderBy('key');

        if ($key = $request->validated('key')) {
            $query->where('key', $key);
        }

        $scopeType = $request->validated('scope_type');
        $scopeId = $request->validated('scope_id');

        if ($scopeType === 'supplier' && $scopeId !== null) {
            $query->where('supplier_id', $scopeId)->whereNull('product_id');
        } elseif ($scopeType === 'product' && $scopeId !== null) {
            $query->where('product_id', $scopeId)->whereNull('supplier_id');
        }

        $paginator = $query->paginate($request->perPage());

        return ApiResponse::ok(
            BusinessSettingResource::collection($paginator->loadMissing(['supplier', 'product'])),
            [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ]
        );
    }

    /**
     * Read one business setting.
     *
     * Optional `supplier_id` or `product_id` query parameters scope the
     * lookup. Without either, the global setting is returned.
     */
    public function show(string $key, Request $request): JsonResponse
    {
        $supplierId = $request->filled('supplier_id') ? (int) $request->query('supplier_id') : null;
        $productId = $request->filled('product_id') ? (int) $request->query('product_id') : null;

        $query = BusinessSetting::where('key', $key)
            ->when($supplierId !== null, fn ($q) => $q->where('supplier_id', $supplierId))
            ->when($supplierId === null, fn ($q) => $q->whereNull('supplier_id'))
            ->when($productId !== null, fn ($q) => $q->where('product_id', $productId))
            ->when($productId === null, fn ($q) => $q->whereNull('product_id'));

        $setting = $query->first();

        if ($setting === null) {
            return ApiResponse::error(
                'setting.not_found',
                "No business setting '{$key}' found.",
                null,
                404,
            );
        }

        return ApiResponse::ok(
            new BusinessSettingResource($setting->load(['supplier', 'product'])),
        );
    }

    /**
     * Create or update a business setting.
     *
     * The `value` is stored as a string; `type` declares how to cast it back
     * when read. The setting is scoped to at most one of supplier or product.
     */
    public function update(string $key, UpdateBusinessSettingRequest $request): JsonResponse
    {
        $supplierId = $request->validated('supplier_id', null);
        $productId = $request->validated('product_id', null);

        try {
            app(BusinessSettingsService::class)->set(
                $key,
                $request->validated('value'),
                $request->validated('type'),
                $supplierId,
                $productId,
            );
        } catch (InvalidSettingValue $e) {
            return ApiResponse::error('setting.invalid_value', $e->getMessage(), null, 422);
        }

        $setting = BusinessSetting::where('key', $key)
            ->when($supplierId !== null, fn ($q) => $q->where('supplier_id', $supplierId))
            ->when($supplierId === null, fn ($q) => $q->whereNull('supplier_id'))
            ->when($productId !== null, fn ($q) => $q->where('product_id', $productId))
            ->when($productId === null, fn ($q) => $q->whereNull('product_id'))
            ->first();

        return ApiResponse::ok(
            new BusinessSettingResource($setting->load(['supplier', 'product'])),
        );
    }
}
