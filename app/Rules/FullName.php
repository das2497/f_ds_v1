<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A first and a last name. AliExpress rejects a one-word recipient (code
 * B_DROPSHIPPER_DELIVERY_ADDRESS_VALIDATE_FAIL, "Please enter your first
 * name"), which would only surface after the customer has paid.
 */
class FullName implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! preg_match('/\p{L}\S*\s+\S*\p{L}/u', $value)) {
            $fail('Please enter both a first and a last name.');
        }
    }
}
