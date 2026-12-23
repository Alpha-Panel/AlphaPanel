<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * The part of a mail address before the "@", as the panel hands it to the mail
 * server. Limited to the characters of an ordinary mailbox name: the address is
 * built from it, so "user@other-domain#" would name a mailbox of another domain.
 */
class MailLocalPart implements ValidationRule
{
    /** For route parameters. */
    public const ROUTE_PATTERN = '[A-Za-z0-9._%+\-]{1,64}';

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! self::matches($value)) {
            $fail(__('The :attribute may only contain letters, numbers and the characters . _ % + -'));
        }
    }

    public static function matches(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A'.self::ROUTE_PATTERN.'\z/', $value) === 1;
    }
}
