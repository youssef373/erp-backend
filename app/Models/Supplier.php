<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A supplier we purchase goods from.
 *
 * The PO approval limit is stored per supplier in the business_settings
 * table, keyed by this supplier's id.
 *
 * @property int $id
 * @property string $name
 * @property string|null $contact_email
 * @property string|null $phone
 * @property string|null $address
 * @property bool $is_active
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 *
 * @method static \Database\Factories\SupplierFactory factory(...$parameters)
 */
#[Fillable(['name', 'contact_email', 'phone', 'address', 'is_active'])]
#[Hidden([])]
class Supplier extends Model
{
    use HasFactory;

    /**
     * The business settings scoped to this supplier.
     */
    public function settings(): HasMany
    {
        return $this->hasMany(BusinessSetting::class, 'supplier_id');
    }
}
