<?php

namespace App\Exceptions;

use DomainException;

/**
 * Thrown when code attempts to supply, change or discard a document's number.
 */
final class DocumentNumberImmutable extends DomainException
{
    /**
     * A new document cannot arrive with a number; only the lifecycle assigns one.
     */
    public static function cannotPreassign(): self
    {
        return new self('A document number cannot be supplied on creation.');
    }

    /**
     * A document's assigned number cannot be changed after creation.
     */
    public static function cannotChange(): self
    {
        return new self('A document number cannot be changed once assigned.');
    }

    /**
     * A numbered document cannot be deleted, because that would leave a gap in the sequence.
     */
    public static function cannotDelete(): self
    {
        return new self('A document that has a number cannot be deleted; cancel it instead.');
    }
}
