<?php

namespace App\Rules;

use App\Support\SystemAccount;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Validates the username of a new or renamed FTP user.
 *
 * The name becomes a Linux account inside the PHP containers and the identity
 * of every command the tenant runs, so system account names and anything that
 * is read as a numeric uid are refused. Pass the current username as `$except`
 * so an account created before this rule existed can still be saved unchanged
 * (for example when only its password is updated).
 */
class FtpUsername implements ValidationRule
{
    public function __construct(private readonly ?string $except = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            $fail(__('The FTP username is invalid.'));

            return;
        }

        if ($this->except !== null && $value === $this->except) {
            return;
        }

        if (! SystemAccount::isValidNewUsername($value)) {
            $fail(__('The FTP username must be 3-32 characters long, start with a lowercase letter, contain only lowercase letters, digits, hyphens or underscores, and must not be a reserved system name.'));
        }
    }
}
