<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Validate the comma-separated list of CORS origins of a domain.
 *
 * The origins are written into the domain's Caddyfile: a single one as the
 * value of a header matcher, several as string literals of a CEL expression.
 * A value that is more than a plain origin can end the string or the token it
 * is placed in and continue as configuration, so every entry has to be exactly
 * "*", "null" or scheme://host[:port].
 */
class CorsOrigins implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return;
        }

        if (! is_string($value)) {
            $fail(__('The :attribute must be "*" or a comma-separated list of origins such as https://example.com.'));

            return;
        }

        foreach (explode(',', $value) as $origin) {
            $origin = trim($origin);

            if ($origin !== '' && ! self::isValidOrigin($origin)) {
                $fail(__('The :attribute must be "*" or a comma-separated list of origins such as https://example.com.'));

                return;
            }
        }
    }

    /**
     * Whether a single entry is an origin as a browser sends it: a scheme, a
     * host name or address and an optional port, without path, credentials,
     * white space or quotes.
     */
    public static function isValidOrigin(string $origin): bool
    {
        if ($origin === '*' || $origin === 'null') {
            return true;
        }

        return strlen($origin) <= 255
            && preg_match('/\A[A-Za-z][A-Za-z0-9+.\-]*:\/\/(?:[A-Za-z0-9._\-]+|\[[0-9A-Fa-f:.]+\])(?::[0-9]{1,5})?\z/', $origin) === 1;
    }
}
