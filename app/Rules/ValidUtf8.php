<?php

declare(strict_types=1);

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Rejects strings that are not valid UTF-8. Used for identifiers (click ids, cookies, keys) that must
 * be stored and forwarded verbatim: scrubbing them would silently change the attribution value, so a
 * malformed one is refused instead. Non-strings are left to the `string` rule.
 */
final class ValidUtf8 implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && ! mb_check_encoding($value, 'UTF-8')) {
            $fail('The :attribute must be valid UTF-8 text.');
        }
    }
}
