<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Validate an RFC-1123 hostname before it is written into Caddyfiles, Apache
 * vhosts and shell scripts. Rejects anything that could break out of a server
 * block or inject a directive (whitespace, braces, control characters, etc.).
 *
 * A leading "*." wildcard label is accepted only when explicitly allowed, for
 * the modes that legitimately use wildcard subdomains.
 */
class ValidHostname implements ValidationRule
{
    public function __construct(private bool $allowWildcard = false) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! self::matches($value, $this->allowWildcard)) {
            $fail(__('The :attribute must be a valid hostname.'));
        }
    }

    /**
     * The same check for code that writes a name into a configuration file
     * without having gone through a form request.
     */
    public static function matches(mixed $value, bool $allowWildcard = false): bool
    {
        if (! is_string($value)) {
            return false;
        }

        $host = $value;

        if ($allowWildcard && str_starts_with($host, '*.')) {
            $host = substr($host, 2);
        }

        // \A...\z, not ^...$: "$" also matches before a trailing line break.
        return preg_match('/\A(?=.{1,253}\z)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,}\z/i', $host) === 1;
    }
}
