<?php

namespace App\Exceptions;

use DomainException;

/**
 * Thrown when a change would leave the system without an active Admin, so
 * nobody could manage users any more.
 */
final class LastActiveAdmin extends DomainException
{
    /**
     * The user is the only active Admin and the change would deactivate them
     * or take the Admin role away.
     */
    public static function cannotBeRemoved(): self
    {
        return new self('The last active Admin cannot be deactivated or lose the Admin role.');
    }
}
