<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A value that supervisord reads back, from the environment= line of a
 * program, exactly as it was written.
 *
 * That line has no way to escape anything. A value ends at the next quote of
 * the kind that opened it, a backslash in front of it changes nothing, the
 * quotes at both ends of what was read are thrown away, and a ; or # after a
 * space ends the line as a comment. One line that does not parse stops
 * supervisord from loading any of its programs, those of every other site
 * included, so a value that cannot be written is refused here.
 */
class SupervisorEnvValue implements DataAwareRule, ValidationRule
{
    /** Run for a value of nothing but white space too: a line break is one. */
    public bool $implicit = true;

    /** @var array<string, mixed> */
    private array $data = [];

    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return;
        }

        $name = data_get($this->data, preg_replace('/\.value\z/', '.key', $attribute));
        $name = is_string($name) && $name !== '' ? $name : $attribute;

        $problem = is_string($value) ? self::problemWith($value) : 'The value of :name must be text.';

        if ($problem !== null) {
            $fail(__($problem, ['name' => $name]));
        }
    }

    /**
     * The value in quotes, as it goes after NAME= on the line, or null when no
     * quoting holds it. A value that only loses the quotes at its ends is still
     * written: it does no harm to the line, and it was accepted before.
     */
    public static function quote(string $value): ?string
    {
        if (self::breaksTheLine($value) !== null) {
            return null;
        }

        $quote = str_contains($value, '"') ? "'" : '"';

        // %(name)s is expanded by supervisord, %% is how it spells a percent sign.
        return $quote.str_replace('%', '%%', $value).$quote;
    }

    /** Why supervisord would not read this value back as it is (a message with :name), or null when it would. */
    public static function problemWith(string $value): ?string
    {
        return self::breaksTheLine($value) ?? (
            preg_match('/\A[\'"]|[\'"]\z/', $value) === 1
                ? 'The value of :name may not begin or end with a quote.'
                : null
        );
    }

    private static function breaksTheLine(string $value): ?string
    {
        return match (true) {
            preg_match('//u', $value) !== 1 => 'The value of :name must be valid UTF-8 text.',
            preg_match('/\p{Cc}/u', $value) === 1 => 'The value of :name may not contain tabs, line breaks or other control characters.',
            str_contains($value, '"') && str_contains($value, "'") => 'The value of :name may contain single quotes or double quotes, but not both.',
            // What Python calls a space, once the control characters are gone.
            preg_match('/\p{Z}[;#]/u', $value) === 1 => 'The value of :name may not have a ; or a # right after a space.',
            // Replaced by the directory of the file before anything else is read, the doubled percent sign included.
            str_contains($value, '%(here)s') => 'The value of :name may not contain %(here)s.',
            default => null,
        };
    }
}
