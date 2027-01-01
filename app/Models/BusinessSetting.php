<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One piece of business configuration: a typed key/value pair, optionally
 * scoped to a supplier or a product.
 *
 * Global settings (e.g. the stock count threshold) have both scope columns
 * null. Per-supplier settings (e.g. the PO approval limit) set supplier_id.
 * Per-product settings (e.g. the tax rate) set product_id. The combination
 * of key, supplier_id and product_id is unique.
 *
 * @property int $id
 * @property string $key
 * @property string $value
 * @property string $type 'integer' | 'decimal' | 'boolean' | 'string'
 * @property int|null $supplier_id
 * @property int|null $product_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @method static \Database\Factories\BusinessSettingFactory factory(...$parameters)
 */
#[Fillable(['key', 'value', 'type', 'supplier_id', 'product_id'])]
#[Hidden([])]
class BusinessSetting extends Model
{
    use HasFactory;

    /**
     * The supplier this setting is scoped to, or null for a global setting.
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    /**
     * The product this setting is scoped to, or null for a global setting.
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * The stored value cast to its declared type.
     */
    public function typedValue(): mixed
    {
        return match ($this->type) {
            'integer' => (int) $this->value,
            'decimal' => (float) $this->value,
            'boolean' => filter_var($this->value, FILTER_VALIDATE_BOOLEAN),
            default => $this->value,
        };
    }

    /**
     * Whether the given value is valid for this setting's type.
     */
    public function isValidValue(mixed $value): bool
    {
        return match ($this->type) {
            'integer' => is_int($value) || (is_string($value) && preg_match('/^-?\d+$/', $value) === 1),
            'decimal' => is_numeric($value),
            'boolean' => is_bool($value) || in_array($value, [true, false, 'true', 'false', 0, 1, '0', '1'], true),
            default => is_string($value),
        };
    }
}
