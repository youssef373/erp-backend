<?php

namespace App\Http\Resources;

use App\Models\BusinessSetting;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One business setting as returned by the settings endpoints.
 *
 * @mixin BusinessSetting
 *
 * @property int $id
 * @property string $key
 * @property string $value
 * @property string $type
 * @property int|null $supplier_id
 * @property int|null $product_id
 */
class BusinessSettingResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array{id: int, key: string, value: string, type: string, supplier_id: ?int, product_id: ?int, typed_value: mixed, supplier: ?array{id: int, name: string}, product: ?array{id: int, sku: string, name: string}, created_at: string, updated_at: string}
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'key' => $this->key,
            'value' => $this->value,
            'type' => $this->type,
            'typed_value' => $this->typedValue(),
            'supplier_id' => $this->supplier_id,
            'product_id' => $this->product_id,
            'supplier' => $this->whenLoaded('supplier', function (): array {
                return [
                    'id' => $this->supplier->id,
                    'name' => $this->supplier->name,
                ];
            }),
            'product' => $this->whenLoaded('product', function (): array {
                return [
                    'id' => $this->product->id,
                    'sku' => $this->product->sku,
                    'name' => $this->product->name,
                ];
            }),
            'created_at' => $this->created_at->toIso8601String(),
            'updated_at' => $this->updated_at->toIso8601String(),
        ];
    }
}
