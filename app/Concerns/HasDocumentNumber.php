<?php

namespace App\Concerns;

use App\Contracts\DocumentStatus;
use App\Exceptions\DocumentNumberImmutable;
use App\Services\DocumentNumberGenerator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Assigns a gapless, immutable document_number the first time a document enters a non-editable state.
 *
 * While a document is still editable (Draft, and states such as Sent that allow
 * editing) it has no number, so it can be deleted without leaving a hole in the
 * sequence. Once assigned, the number never changes, even if the document later
 * returns to an editable state, and a numbered document can never be deleted.
 *
 * The using model must also use HasLifecycle, have a nullable `document_number`
 * column and implement `documentNumberPrefix()`. The number is assigned during
 * the lifecycle transition, which always runs in a transaction on the default
 * connection, so a rolled-back transition rolls the counter back too.
 */
trait HasDocumentNumber
{
    use RefusesQuietWrites;

    /**
     * The short prefix used in formatted document numbers (e.g. 'PO', 'SO', 'INV').
     */
    abstract public function documentNumberPrefix(): string;

    /**
     * Registers the hooks that protect, assign and clear document_number.
     */
    public static function bootHasDocumentNumber(): void
    {
        static::creating(function (Model $document): void {
            if ($document->getAttribute('document_number') !== null) {
                throw DocumentNumberImmutable::cannotPreassign();
            }
        });

        static::updating(function (Model $document): void {
            if ($document->isDirty('document_number')) {
                throw DocumentNumberImmutable::cannotChange();
            }

            if ($document->getOriginal('document_number') === null && $document->isEnteringLockedState()) {
                $document->assignDocumentNumber();
            }
        });

        static::deleting(function (Model $document): void {
            if ($document->hasStoredDocumentNumber()) {
                throw DocumentNumberImmutable::cannotDelete();
            }
        });

        static::replicating(function (Model $copy): void {
            $copy->setAttribute('document_number', null);
        });
    }

    /**
     * Whether the pending save moves the document into a state that no longer allows editing.
     */
    private function isEnteringLockedState(): bool
    {
        $status = $this->getAttribute('status');

        return $this->isDirty('status')
            && $status instanceof DocumentStatus
            && ! $status->isEditable();
    }

    /**
     * Whether the row as stored right now carries a number. Reads the row, so an
     * out-of-date in-memory copy cannot let a numbered document be deleted.
     */
    private function hasStoredDocumentNumber(): bool
    {
        $query = $this->newQueryWithoutScopes()->whereKey($this->getKey());

        if (DB::transactionLevel() > 0) {
            $query->lockForUpdate();
        }

        return $query->value('document_number') !== null;
    }

    /**
     * Allocates the next number for this document type and writes it onto the model.
     */
    private function assignDocumentNumber(): void
    {
        $connection = $this->getConnection();

        if ($connection !== app('db')->connection() || $connection->transactionLevel() === 0) {
            throw new LogicException('Numbered documents must be numbered in a transaction on the default connection.');
        }

        $this->setAttribute(
            'document_number',
            app(DocumentNumberGenerator::class)->next($this->documentNumberPrefix()),
        );
    }
}
