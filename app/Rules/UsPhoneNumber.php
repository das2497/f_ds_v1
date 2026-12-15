<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A 10-digit US phone number, in any formatting, with or without the
 * leading country code — what AliExpressService::createOrder() sends on.
 */
class UsPhoneNumber implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $digits = is_string($value) ? preg_replace('/\D+/', '', $value) : '';

        if (! preg_match('/^1?\d{10}$/', $digits)) {
            $fail('Please enter a valid 10-digit US phone number.');
        }
    }
}
