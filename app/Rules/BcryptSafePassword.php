<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

/**
 * Refuses passwords that bcrypt cannot hash in full. It ignores everything
 * after 72 bytes and fails on a null byte.
 */
final class BcryptSafePassword implements ValidationRule
{
    /**
     * The number of bytes bcrypt reads.
     */
    private const MAX_BYTES = 72;

    /**
     * Run the validation rule. Values that are not strings are left to the
     * `string` rule.
     *
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            return;
        }

        if (strlen($value) > self::MAX_BYTES) {
            $fail('The :attribute field must not be greater than '.self::MAX_BYTES.' bytes.');
        }

        if (str_contains($value, "\0")) {
            $fail('The :attribute field must not contain null bytes.');
        }
    }
}
