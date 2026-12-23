<?php

namespace App\Rules;

use App\Models\User;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A field that only panel administrators may change.
 *
 * Forms send every field back, so anyone else may submit the value that is
 * already stored, but not a different one. Text is compared without regard to
 * line endings and surrounding white space, which the browser and the request
 * middleware change on the way.
 *
 * Used for settings that configure the shared web server rather than the
 * tenant's own site: hand-written Caddy handlers and ModSecurity rules.
 */
class AdminOnlyField implements ValidationRule
{
    public function __construct(private ?User $user, private mixed $stored) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($this->user?->isAdmin()) {
            return;
        }

        $unchanged = is_bool($this->stored)
            ? filter_var($value, FILTER_VALIDATE_BOOLEAN) === $this->stored
            : self::text($value) === self::text($this->stored);

        if (! $unchanged) {
            $fail(__('Only an administrator can change the :attribute.'));
        }
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value)
            ? trim(str_replace(["\r\n", "\r"], "\n", (string) $value))
            : '';
    }
}
