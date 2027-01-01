<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A product we buy and sell.
 *
 * The tax rate is stored per product in the business_settings table,
 * keyed by this product's id.
 *
 * @property int $id
 * @property string $sku
 * @property string $name
 * @property string|null $description
 * @property float $unit_price
 * @property bool $is_active
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @method static \Database\Factories\ProductFactory factory(...$parameters)
 */
#[Fillable(['sku', 'name', 'description', 'unit_price', 'is_active'])]
#[Hidden([])]
class Product extends Model
{
    use HasFactory;

    /**
     * The business settings scoped to this product.
     */
    public function settings(): HasMany
    {
        return $this->hasMany(BusinessSetting::class, 'product_id');
    }
}
