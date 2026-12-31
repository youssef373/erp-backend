<?php

namespace App\Services;

use App\Exceptions\InvalidSettingValue;
use App\Exceptions\SettingNotFound;
use App\Models\BusinessSetting;
use InvalidArgumentException;

/**
 * Reads and writes typed business settings.
 *
 * Settings are key/value pairs with a declared type. They can be global
 * (both scope columns null), scoped to a supplier (supplier_id set), or
 * scoped to a product (product_id set).
 */
final class BusinessSettingsService
{
    /**
     * The types a setting may declare.
     *
     * @var list<string>
     */
    private const TYPES = ['integer', 'decimal', 'boolean', 'string'];

    /**
     * Reads a setting's value, cast to its declared type.
     *
     * @throws SettingNotFound When no setting matches the key and scope.
     */
    public function get(string $key, ?int $supplierId = null, ?int $productId = null): mixed
    {
        $setting = BusinessSetting::where('key', $key)
            ->when($supplierId !== null, fn ($q) => $q->where('supplier_id', $supplierId))
            ->when($supplierId === null, fn ($q) => $q->whereNull('supplier_id'))
            ->when($productId !== null, fn ($q) => $q->where('product_id', $productId))
            ->when($productId === null, fn ($q) => $q->whereNull('product_id'))
            ->first();

        if ($setting === null) {
            throw SettingNotFound::forKey($key, $supplierId, $productId);
        }

        return $setting->typedValue();
    }

    /**
     * Creates or updates a setting.
     *
     * The value is stored as a string; `type` declares how to cast it back
     * when reading. The value is validated against the type before it is stored.
     *
     * @param  mixed  $value  The value to store.
     *
     * @throws InvalidSettingValue When the type is unknown or the value does not match the type.
     */
    public function set(string $key, mixed $value, string $type, ?int $supplierId = null, ?int $productId = null): void
    {
        $this->validateType($type, $key);
        $this->validateValue($type, $value, $key);

        $setting = BusinessSetting::where('key', $key)
            ->when($supplierId !== null, fn ($q) => $q->where('supplier_id', $supplierId))
            ->when($supplierId === null, fn ($q) => $q->whereNull('supplier_id'))
            ->when($productId !== null, fn ($q) => $q->where('product_id', $productId))
            ->when($productId === null, fn ($q) => $q->whereNull('product_id'))
            ->first();

        $attributes = [
            'value' => (string) $value,
            'type' => $type,
            'supplier_id' => $supplierId,
            'product_id' => $productId,
        ];

        if ($setting !== null) {
            $setting->update($attributes);
        } else {
            $attributes['key'] = $key;
            BusinessSetting::create($attributes);
        }
    }

    /**
     * Whether the given type is one of the allowed setting types.
     */
    private function validateType(string $type, string $key): void
    {
        if (! in_array($type, self::TYPES, true)) {
            throw new InvalidArgumentException("Unknown setting type '{$type}' for '{$key}'. Allowed types: ".implode(', ', self::TYPES));
        }
    }

    /**
     * Whether the given value is valid for the declared type.
     */
    private function validateValue(string $type, mixed $value, string $key): void
    {
        $valid = match ($type) {
            'integer' => is_int($value) || (is_string($value) && preg_match('/^-?\d+$/', $value) === 1),
            'decimal' => is_numeric($value),
            'boolean' => is_bool($value) || in_array($value, [true, false, 'true', 'false', 0, 1, '0', '1'], true),
            'string' => is_string($value),
        };

        if (! $valid) {
            throw InvalidSettingValue::forType($key, $type, $value);
        }
    }
}
