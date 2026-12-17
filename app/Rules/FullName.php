<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A first and a last name of at least two characters each, at most 32
 * characters in all. AliExpress rejects any other recipient name (code
 * B_DROPSHIPPER_DELIVERY_ADDRESS_VALIDATE_FAIL, "Please enter your first
 * name" or "Please enter between 2 - 32 characters" for a name like
 * "Nimal T"), which would only surface after the customer has paid.
 */
class FullName implements ValidationRule
{
    public const MAX_LENGTH = 32;

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $problem = is_string($value) ? self::problem($value) : 'Please enter both a first and a last name.';

        if ($problem !== null) {
            $fail($problem);
        }
    }

    /**
     * Why a name would be rejected, or null when it is fine.
     */
    public static function problem(string $name): ?string
    {
        $words = preg_split('/\s+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY);

        if (count($words) < 2 || ! preg_match('/\p{L}/u', $words[0]) || ! preg_match('/\p{L}/u', end($words))) {
            return 'Please enter both a first and a last name.';
        }

        if (mb_strlen($words[0]) < 2 || mb_strlen(end($words)) < 2) {
            return 'Please enter your full first and last name (at least 2 characters each, not an initial).';
        }

        if (mb_strlen(implode(' ', $words)) > self::MAX_LENGTH) {
            return 'Please keep the name to '.self::MAX_LENGTH.' characters or fewer.';
        }

        return null;
    }
}
