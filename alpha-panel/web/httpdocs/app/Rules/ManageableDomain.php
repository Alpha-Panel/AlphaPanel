<?php

namespace App\Rules;

use App\Models\Domain;
use App\Models\User;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * The id of a domain the user is allowed to change.
 *
 * A parent or linked domain hands its owner, its directory tree or its web root
 * to the domain that refers to it, so naming one takes the same right as editing
 * it. A domain of somebody else is answered like an id that does not exist.
 */
class ManageableDomain implements ValidationRule
{
    /**
     * @param  int|null  $unchangedId  Id that is stored already and may be sent back as it is.
     */
    public function __construct(private ?User $user, private ?int $unchangedId = null) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return;
        }

        $id = self::wholeNumber($value);

        if ($id !== null && $id === $this->unchangedId) {
            return;
        }

        $domain = $id !== null ? Domain::find($id) : null;

        if ($domain === null || $this->user === null || $this->user->cannot('update', $domain)) {
            $fail('validation.exists')->translate();
        }
    }

    /**
     * The id as the database will store it, or null.
     *
     * Only digits name a domain. "5.5" would be checked here as domain 5 and
     * stored by the database as domain 6, and "5.0" is domain 5 spelled so that
     * a comparison of strings does not see it.
     */
    private static function wholeNumber(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value > 0 ? $value : null;
        }

        return is_string($value) && preg_match('/\A[1-9][0-9]{0,17}\z/', $value) === 1 ? (int) $value : null;
    }
}
