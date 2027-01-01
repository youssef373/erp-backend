<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/**
 * Generates gapless sequential document numbers per document type and calendar year.
 *
 * Must be called inside a database transaction that also stores the number on
 * its document. The counter increment then commits or rolls back together with
 * that document, so a failure can never consume a number.
 */
class DocumentNumberGenerator
{
    /**
     * Allocates and formats the next sequential number for the given document type and year.
     *
     * The sequence row is locked with `SELECT ... FOR UPDATE` and incremented, so
     * concurrent callers queue on the row lock and never receive the same number.
     * The row is locked before any insert is tried, because an insert that hits an
     * existing row takes a shared lock that deadlocks with the next caller's
     * exclusive lock. Only a missing row is inserted, at 0, and then locked. These
     * are plain statements that behave the same way on MySQL, PostgreSQL and SQLite.
     *
     * On MySQL, several transactions creating the same new row at the same moment
     * can still deadlock on gap locks. MySQL then rolls back the victim's whole transaction,
     * which is safe because nothing was committed. The caller retries the outer
     * transaction (HasLifecycle::transitionTo() does so automatically).
     *
     * @throws LogicException When called outside a database transaction.
     * @throws InvalidArgumentException When the document type prefix is empty.
     */
    public function next(string $documentType, ?int $year = null): string
    {
        if ($documentType === '') {
            throw new InvalidArgumentException('Document type prefix cannot be empty.');
        }

        if (DB::transactionLevel() === 0) {
            throw new LogicException('Document numbers must be allocated inside the transaction that stores them.');
        }

        $targetYear = $year ?? now()->year;
        $now = now();

        $sequence = $this->lockSequence($documentType, $targetYear);

        if ($sequence === null) {
            DB::table('document_sequences')->insertOrIgnore([
                'document_type' => $documentType,
                'year' => $targetYear,
                'last_number' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            $sequence = $this->lockSequence($documentType, $targetYear);
        }

        $nextNumber = (int) $sequence->last_number + 1;

        DB::table('document_sequences')
            ->where('id', $sequence->id)
            ->update(['last_number' => $nextNumber, 'updated_at' => $now]);

        return sprintf('%s-%d-%04d', $documentType, $targetYear, $nextNumber);
    }

    /**
     * Reads the sequence row for the type and year with an exclusive row lock, or null if it does not exist yet.
     */
    private function lockSequence(string $documentType, int $year): ?object
    {
        return DB::table('document_sequences')
            ->where('document_type', $documentType)
            ->where('year', $year)
            ->lockForUpdate()
            ->first(['id', 'last_number']);
    }
}
