<?php

namespace App\Models;

use App\Concerns\RefusesQuietWrites;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One recorded state change of a lifecycle document: who, when, from and to.
 *
 * Entries are append-only. The model refuses to update or delete a stored
 * entry, and database triggers refuse it too. A null user means a system
 * action; a null from_status marks the document's creation.
 *
 * @property int $id
 * @property string $auditable_type
 * @property int $auditable_id
 * @property int|null $user_id
 * @property string|null $from_status
 * @property string $to_status
 * @property Carbon|null $created_at
 */
class DocumentAuditEntry extends Model
{
    use RefusesQuietWrites;

    /**
     * Entries are never updated, so there is no updated_at column.
     */
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    /**
     * Casts the creation time to a date.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    /**
     * The user who made the change, or null for a system action.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * The document the change happened to.
     */
    public function auditable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * Inserts a new entry; refuses to save an entry that already exists.
     *
     * @param  array<string, mixed>  $options
     *
     * @throws LogicException When the entry is already stored.
     */
    public function save(array $options = []): bool
    {
        if ($this->exists) {
            throw $this->appendOnly();
        }

        return parent::save($options);
    }

    /**
     * Always refused: audit entries cannot be deleted.
     *
     * @throws LogicException
     */
    public function delete(): never
    {
        throw $this->appendOnly();
    }

    /**
     * Builds the exception thrown by refused writes.
     */
    private function appendOnly(): LogicException
    {
        return new LogicException('Document audit entries are append-only.');
    }
}
