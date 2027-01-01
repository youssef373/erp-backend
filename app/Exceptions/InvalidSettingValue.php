<?php

namespace App\Exceptions;

use DomainException;

/**
 * Thrown when a value does not match the declared type of a business setting.
 */
final class InvalidSettingValue extends DomainException
{
    /**
     * The value cannot be cast to the setting's declared type.
     *
     * @param  mixed  $value  The value that failed validation.
     */
    public static function forType(string $key, string $type, mixed $value): self
    {
        return new self("Invalid value for business setting '{$key}' (expected type '{$type}'): ".var_export($value, true).'.');
    }
}
