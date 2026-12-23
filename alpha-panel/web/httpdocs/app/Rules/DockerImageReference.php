<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * The name of a container image: [registry[:port]/]path[:tag][@digest].
 *
 * The name becomes part of the path of calls to the Docker API and to Docker
 * Hub. A name like "../containers/<name>" would turn the question about an
 * image into one about a container, whose answer holds its environment.
 */
class DockerImageReference implements ValidationRule
{
    private const HOST = '[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?)*(?::[0-9]{1,5})?';

    private const COMPONENT = '[a-z0-9]+(?:(?:[._]|__|-+)[a-z0-9]+)*';

    private const TAG = '[A-Za-z0-9_][A-Za-z0-9_.-]{0,127}';

    private const DIGEST = '[a-z0-9]+(?:[+._-][a-z0-9]+)*:[A-Fa-f0-9]{32,128}';

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! self::matches($value)) {
            $fail(__('The :attribute is not a valid image name.'));
        }
    }

    public static function matches(mixed $value): bool
    {
        if (! is_string($value) || strlen($value) > 255) {
            return false;
        }

        $pattern = '~\A(?:'.self::HOST.'/)?'.self::COMPONENT.'(?:/'.self::COMPONENT.')*'
            .'(?::'.self::TAG.')?(?:@'.self::DIGEST.')?\z~';

        return preg_match($pattern, $value) === 1;
    }
}
