<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Str;

/**
 * Guard hand-written ModSecurity (SecLang) rules before they are written raw
 * into a domain's generated WAF config and loaded by Coraza.
 *
 * SecLang can switch the engine off, write audit logs to any file, fetch rules
 * from a URL, read files and run programs. Free-form rules are therefore limited
 * to SecRule, SecAction and SecMarker, and to operators and actions that only
 * look at the request. Comments and blank lines are ignored.
 *
 * The text is read the way Coraza reads it (internal/seclang/parser.go): every
 * line is trimmed, a line starting with "#" is dropped wherever it stands, a
 * line ending in a backslash continues on the next one, and the directive is
 * the text before the first space. Reading it any other way lets a directive
 * through: Coraza trims with Go's strings.TrimSpace, which also removes form
 * feeds and Unicode spaces, so a line that starts with one of those is a
 * directive to Coraza and was not one to this rule. Such characters are refused.
 *
 * This is not a scope check: an accepted rule still applies to every site that
 * shares the WAF, which is why only panel administrators may write them.
 */
class SafeModSecurityRules implements ValidationRule
{
    /**
     * The only SecLang directives allowed. Anything else (engine, logging,
     * include, remote rules, request-body handling, etc.) is rejected outright.
     *
     * @var list<string>
     */
    private const ALLOWED_DIRECTIVES = [
        'secrule',
        'secaction',
        'secmarker',
    ];

    /**
     * Substrings that must never appear anywhere in the input, regardless of
     * position: actions that change the process environment or inject content,
     * and operators that run a program (@inspectFile), read a file when the
     * rule is loaded (@pmFromFile, @pmf, @ipMatchFromFile, @ipMatchF,
     *
     * @validateSchema) or query a DNS server on every request (@rbl).
     *
     * "lua" used to be listed. Coraza has no Lua support (SecRuleScript is
     * unsupported and exec does nothing), and the word blocked every rule whose
     * message said "evaluate" or "valuable".
     *
     * @var list<string>
     */
    private const DENIED_SUBSTRINGS = [
        'exec:',
        'setenv',
        'append:',
        'prepend:',
        '`',
        'inspectfile',
        'fromfile',
        '@pmf',
        '@ipmatchf',
        '@validateschema',
        '@rbl',
    ];

    /**
     * ctl options that reconfigure the engine. Coraza trims the value of an
     * action and removes one pair of quotes around it, so "ctl: ruleEngine=Off"
     * and "ctl:'ruleEngine=Off'" are the same action as "ctl:ruleEngine=Off".
     */
    private const DENIED_CTL = '/ctl\s*:\s*[\'"]?\s*(ruleengine|auditengine|requestbodyaccess|forcerequestbodyvariable|debugloglevel)/';

    /**
     * Characters that Go's strings.TrimSpace removes from the ends of a line
     * and PHP's trim() does not (or that have no place in a rule file at all):
     * control characters other than tab, LF and CR, and the Unicode spaces and
     * line separators. The "u" flag also refuses text that is not valid UTF-8.
     */
    private const SAFE_CHARACTERS = '/\A[^\x00-\x08\x0B\x0C\x0E-\x1F\x7F\x{0085}\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]*\z/u';

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return;
        }

        $problem = is_string($value)
            ? self::problem($value)
            : ['The :attribute contains invalid rules.', []];

        if ($problem !== null) {
            $fail(__($problem[0], $problem[1]));
        }
    }

    /**
     * Whether stored rules pass the current policy. Used when the rules are
     * rendered, because rows written before a rule was tightened (or through an
     * endpoint that did not validate them) are still in the database.
     */
    public static function isSafe(?string $rules): bool
    {
        return $rules === null || $rules === '' || self::problem($rules) === null;
    }

    /**
     * @return array{0: string, 1: array<string, string>}|null message and its replacements, or null when acceptable
     */
    private static function problem(string $value): ?array
    {
        // A CR that is not part of CRLF is a line break here and not for Coraza.
        if (preg_match(self::SAFE_CHARACTERS, $value) !== 1 || preg_match('/\r(?!\n)/', $value) === 1) {
            return ['The :attribute contains invalid characters.', []];
        }

        if (($needle = self::deniedSubstring(self::fold($value))) !== null) {
            return ['The :attribute contains a blocked action: :pattern', ['pattern' => $needle]];
        }

        $lines = self::logicalLines($value);

        if ($lines === null) {
            return ['The :attribute ends with an unfinished line.', []];
        }

        foreach ($lines as $line) {
            $directive = self::fold(explode(' ', $line, 2)[0]);

            if (! in_array($directive, self::ALLOWED_DIRECTIVES, true)) {
                return ['The :attribute contains a blocked directive: :pattern', ['pattern' => Str::limit($directive, 40)]];
            }

            // Again on the joined line: a continuation can put a blocked word together.
            $folded = self::fold($line);

            if (($needle = self::deniedSubstring($folded)) !== null) {
                return ['The :attribute contains a blocked action: :pattern', ['pattern' => $needle]];
            }

            if (preg_match(self::DENIED_CTL, $folded, $match) === 1) {
                return ['The :attribute contains a blocked action: :pattern', ['pattern' => 'ctl:'.$match[1]]];
            }
        }

        return null;
    }

    /**
     * The lines Coraza evaluates: trimmed, without comments and blank lines, and
     * with continuation lines joined. Null when the last line is left unfinished.
     *
     * @return list<string>|null
     */
    private static function logicalLines(string $value): ?array
    {
        $lines = [];
        $buffer = '';

        foreach (explode("\n", $value) as $rawLine) {
            $line = trim($rawLine, " \t\r");

            if ($line === '' || $line[0] === '#') {
                continue;
            }

            if (str_ends_with($line, '\\')) {
                $buffer .= substr($line, 0, -1);

                continue;
            }

            $lines[] = $buffer.$line;
            $buffer = '';
        }

        return $buffer === '' ? $lines : null;
    }

    /**
     * Lower case as Go's strings.ToLower gives it for the names that matter
     * here: besides A-Z, two characters outside ASCII become an ASCII letter.
     */
    private static function fold(string $text): string
    {
        return strtolower(strtr($text, ["\u{0130}" => 'i', "\u{212A}" => 'k']));
    }

    private static function deniedSubstring(string $folded): ?string
    {
        foreach (self::DENIED_SUBSTRINGS as $needle) {
            if (str_contains($folded, $needle)) {
                return $needle;
            }
        }

        return null;
    }
}
