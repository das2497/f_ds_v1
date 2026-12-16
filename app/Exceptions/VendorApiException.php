<?php

namespace App\Exceptions;

use Exception;

class VendorApiException extends Exception
{
    /** The vendor answered, and says it no longer sells this product. */
    public bool $productMissing = false;

    /** The problem is the connection or account, so no product would work. */
    public bool $sourceWide = false;

    public static function notConfigured(string $vendor): self
    {
        return self::sourceUnavailable("{$vendor} API credentials are not configured. Add them to .env first.");
    }

    public static function missingSetting(string $vendor, string $envKey): self
    {
        return new self("{$vendor} requires {$envKey} to be set in .env before orders can be submitted.");
    }

    public static function requestRejected(string $vendor, string $message, mixed $code = null): self
    {
        $suffix = $code !== null ? " (code {$code})" : '';

        return new self("{$vendor} rejected the request: {$message}{$suffix}");
    }

    public static function sourceUnavailable(string $message): self
    {
        $exception = new self($message);
        $exception->sourceWide = true;

        return $exception;
    }

    public static function productMissing(string $vendor, ?string $message = null): self
    {
        $exception = new self("{$vendor} no longer offers this product".(filled($message) ? ": {$message}" : '.'));
        $exception->productMissing = true;

        return $exception;
    }
}
