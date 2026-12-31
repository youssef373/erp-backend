<?php

namespace App\Exceptions;

use DomainException;

/**
 * Thrown when a business setting does not exist for the given key and scope.
 */
final class SettingNotFound extends DomainException
{
    /**
     * No setting exists for the given key, optionally scoped to a supplier or product.
     *
     * @param  int|null  $supplierId  The supplier the setting was scoped to, or null for global.
     * @param  int|null  $productId  The product the setting was scoped to, or null for global.
     */
    public static function forKey(string $key, ?int $supplierId = null, ?int $productId = null): self
    {
        $scope = [];
        if ($supplierId !== null) {
            $scope[] = "supplier #{$supplierId}";
        }
        if ($productId !== null) {
            $scope[] = "product #{$productId}";
        }

        $scopeText = $scope !== [] ? implode(' and ', $scope) : 'global';

        return new self("No business setting '{$key}' exists for {$scopeText}.");
    }
}
