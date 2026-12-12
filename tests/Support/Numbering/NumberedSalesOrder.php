<?php

namespace Tests\Support\Numbering;

use App\Concerns\HasDocumentNumber;
use App\Concerns\HasLifecycle;
use Illuminate\Database\Eloquent\Model;
use Tests\Support\Lifecycle\TestDocumentStatus;

/**
 * Throwaway sales order model for document numbering tests.
 */
class NumberedSalesOrder extends Model
{
    use HasDocumentNumber;
    use HasLifecycle;

    protected $table = 'numbered_sales_orders';

    protected $guarded = [];

    protected $attributes = ['status' => 'draft'];

    /**
     * Casts the status column to the test status enum.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['status' => TestDocumentStatus::class];
    }

    /**
     * Only notes stay editable once the document is locked.
     *
     * @return list<string>
     */
    public function lockedStateEditableAttributes(): array
    {
        return ['notes'];
    }

    /**
     * The prefix used for sales order numbers.
     */
    public function documentNumberPrefix(): string
    {
        return 'SO';
    }
}
