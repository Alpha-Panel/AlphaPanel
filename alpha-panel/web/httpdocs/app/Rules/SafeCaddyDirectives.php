<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Guard tenant-supplied Caddy configuration before it is interpolated into, or
 * imported by, the live server block.
 *
 * Two contexts share this rule with different strictness:
 *
 *  - custom.conf (strict): imported INTO the generated server block. The tenant
 *    must not be able to (re)define routing, the filesystem root, TLS material,
 *    the listener, or pull in other config. Strict mode denies all of those.
 *
 *  - custom_caddy_directives (lenient): only used when bypass_reverse_proxy is
 *    on, where the author intentionally writes their own handler (reverse_proxy,
 *    root, respond, file_server, ...). Those are allowed, but RCE, config
 *    inclusion, placeholder exfiltration, listener binding, arbitrary-path
 *    logging and TLS file references are always denied. A handler written this
 *    way can proxy to any internal service and serve any path of the web
 *    server's filesystem, so only panel admins get the lenient policy.
 *
 * Caddy config is whitespace/brace sensitive and supports placeholders, so a
 * single missed token is enough to break the jail. The input is therefore
 * tokenised the way Caddy's own lexer does it (quotes, escapes, comments, line
 * continuations, heredocs, Unicode whitespace) and the checks run on those
 * tokens: every token that starts a line is a directive or subdirective name
 * and is compared with the deny lists, braces must be balanced and laid out
 * the canonical way so the input can never close the block it is placed in,
 * and nothing may be left open at the end of the input, because the panel's
 * own lines follow it.
 */
class SafeCaddyDirectives implements ValidationRule
{
    private const UNQUOTED = 0;

    private const QUOTED = 1;

    private const HEREDOC = 2;

    public function __construct(private bool $strict = true) {}

    /**
     * Substrings that must never appear anywhere in the text, comments
     * included: Caddy substitutes "{$VAR}" in the file before it reads a single
     * line of it. These cover Caddy placeholders that expose host state / read
     * files and parse-time environment substitution.
     *
     * "{args" and "{block" are the placeholders of "import": the input is always
     * imported (as custom.conf or as part of a snippet), and an import without
     * arguments removes such a token, which moves the next one to the start of
     * the line.
     *
     * @var list<string>
     */
    private const DENIED_SUBSTRINGS = [
        '{$',
        '{args',
        '{block',
        '{env.',
        '{system.',
        '{file.',
        '{vars.',
        '{http.vars.',
        '{http.request.tls.client.certificate',
        '`',
    ];

    /**
     * The import and exec directives, refused wherever they appear in a token,
     * whatever its place on the line. A comment is not a token: the panel's own
     * header of custom.conf says "imported", and a note such as "# do not
     * import" is not configuration.
     *
     * @var list<string>
     */
    private const DENIED_WORDS = [
        'import',
        'exec',
    ];

    /**
     * Leading directives denied in every context: they grant remote execution,
     * config inclusion, listener control, TLS file references, or arbitrary
     * file writes via logging.
     *
     * @var list<string>
     */
    private const ALWAYS_DENIED_DIRECTIVES = [
        'import',
        'exec',
        'bind',
        'log',
        'tls',
        'php',
    ];

    /**
     * Leading directives denied only in strict (custom.conf) context: they let
     * a tenant redefine routing or the filesystem root of a block they are only
     * meant to extend, reach internal services, read or write the server's
     * files and environment, or reconfigure shared modules.
     *
     * "vars" is here because "root" is only a shorthand for "vars root <path>",
     * "mercure" because its transport writes a database file to any path, and
     * the matcher names because a matcher block lists them one per line.
     *
     * @var list<string>
     */
    private const STRICT_DENIED_DIRECTIVES = [
        'root',
        'vars',
        'fs',
        'file_server',
        'php_server',
        'php_fastcgi',
        'fastcgi',
        'reverse_proxy',
        'forward_auth',
        'respond',
        'templates',
        'mercure',
        'acme_server',
        'metrics',
        'tracing',
        'log_name',
        'coraza_waf',
        'file',
        'expression',
        'vars_regexp',
        'fail2ban',
    ];

    /**
     * Request matchers denied in strict context wherever a matcher can be named
     * ("@name <matcher> ...", "not <matcher> ..."): they look at the server
     * instead of the request. "expression" is CEL, which can read any
     * placeholder (environment, files) without the braces the substring list
     * looks for; the others test paths and variables of the server.
     *
     * @var list<string>
     */
    private const STRICT_DENIED_MATCHERS = [
        'expression',
        'file',
        'vars',
        'vars_regexp',
        'fail2ban',
    ];

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value === null || $value === '') {
            return;
        }

        if (! is_string($value)) {
            $fail(__('The :attribute contains invalid configuration.'));

            return;
        }

        // CaddyConfigRenderer writes custom_caddy_directives line by line with the
        // trailing whitespace removed, and that alone can change what a line means
        // ("<<EOT " turns into a heredoc, "\ " into a line continuation). The input
        // has to pass as submitted (custom.conf is stored like that) and as rendered.
        $rendered = implode("\n", array_map('rtrim', explode("\n", $value)));

        foreach (array_unique([$value, $rendered]) as $candidate) {
            $violation = $this->violation($candidate);

            if ($violation !== null) {
                $fail($violation);

                return;
            }
        }
    }

    /**
     * The reason this text is refused, or null when it is acceptable.
     */
    private function violation(string $value): ?string
    {
        // Control characters hide text from a check or from the person reviewing
        // it. Caddy drops a CR that is not part of a line break ("re\rverse_proxy"
        // reads as reverse_proxy) and a byte order mark at the start of a file;
        // the other line separators are white space to Caddy and line breaks to
        // everything else. The pattern does not match invalid UTF-8 either.
        if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]|\r(?!\n)|[\x{0085}\x{2028}\x{2029}\x{FEFF}]/u', $value) !== 0) {
            return __('The :attribute contains invalid characters.');
        }

        $lower = strtolower($value);
        foreach (self::DENIED_SUBSTRINGS as $needle) {
            if (str_contains($lower, $needle)) {
                return __('The :attribute contains a blocked directive: :pattern', ['pattern' => $needle]);
            }
        }

        $tokens = self::tokens($value);

        if ($tokens === null) {
            return __('The :attribute contains invalid configuration.');
        }

        foreach ($tokens as [$text]) {
            foreach (self::DENIED_WORDS as $word) {
                if (str_contains(strtolower($text), $word)) {
                    return __('The :attribute contains a blocked directive: :pattern', ['pattern' => $word]);
                }
            }
        }

        $denied = $this->strict
            ? array_merge(self::ALWAYS_DENIED_DIRECTIVES, self::STRICT_DENIED_DIRECTIVES)
            : self::ALWAYS_DENIED_DIRECTIVES;

        $depth = 0;

        foreach ($tokens as $index => $token) {
            [$text, $kind] = $token;
            $previous = $tokens[$index - 1] ?? null;
            $next = $tokens[$index + 1] ?? null;

            // An import drops the backslash of an escaped brace, so "\}" reaches
            // the parser as a real one. It is seen here, on the token, because
            // "\ }" lexes to the same token without the two being next to each
            // other in the input.
            if (str_contains($text, '\\{') || str_contains($text, '\\}')) {
                return __('The :attribute contains invalid configuration.');
            }

            if ($text === '{' || $text === '}') {
                // Caddy has not always told a quoted brace from a real one, so a
                // quoted one is refused instead of guessed at.
                if ($kind !== self::UNQUOTED) {
                    return __('The :attribute contains invalid configuration.');
                }

                // "{" ends the line of its directive and "}" stands alone. Any
                // other layout is either a syntax error or read differently by
                // the parts of Caddy that split the config into directives.
                $endsLine = $next === null || self::startsLineForSure($token, $next);
                $wellPlaced = $text === '{'
                    ? $previous !== null && ! self::startsLine($previous, $token)
                    : $previous === null || self::startsLineForSure($previous, $token);

                if (! $endsLine || ! $wellPlaced) {
                    return __('The :attribute has a misplaced brace: "{" ends the line of its directive and "}" stands on a line of its own.');
                }

                $depth += $text === '{' ? 1 : -1;

                // A closing brace without an opening one would end the block the
                // directives are placed in and continue at server level.
                if ($depth < 0) {
                    return __('The :attribute contains unbalanced braces.');
                }

                continue;
            }

            if ($previous !== null && ! self::mayStartLine($previous, $token)) {
                continue;
            }

            // From here on the token is the name of a directive (or of a
            // subdirective or matcher inside a block).
            if ($kind === self::HEREDOC) {
                return __('The :attribute contains invalid configuration.');
            }

            $name = strtolower($text);
            $definesMatcher = str_starts_with($name, '@');

            if ($this->strict && ($definesMatcher || $name === 'not')) {
                // "@name <quoted text>" is short for an expression matcher.
                if ($definesMatcher && $next !== null && $next[1] !== self::UNQUOTED) {
                    return __('The :attribute contains a blocked directive: :pattern', ['pattern' => 'expression']);
                }

                $position = $index + 1;
                while (isset($tokens[$position]) && strtolower($tokens[$position][0]) === 'not') {
                    $position++;
                }

                $matcher = isset($tokens[$position]) ? strtolower($tokens[$position][0]) : '';

                if (in_array($matcher, self::STRICT_DENIED_MATCHERS, true)) {
                    return __('The :attribute contains a blocked directive: :pattern', ['pattern' => $matcher]);
                }
            }

            // "@name ..." defines a request matcher, it is not a directive.
            if ($definesMatcher) {
                continue;
            }

            if (in_array($name, $denied, true)) {
                return __('The :attribute contains a blocked directive: :pattern', ['pattern' => $name]);
            }
        }

        if ($depth !== 0) {
            return __('The :attribute contains unbalanced braces.');
        }

        return null;
    }

    /**
     * Whether Caddy puts $token on a later line than $previous: its own rule
     * (isNextOnNewLine in caddyconfig/caddyfile/lexer.go), which counts logical
     * lines and so differs from the lines of the text around line continuations
     * and tokens that span lines.
     *
     * @param  array{0: string, 1: int, 2: int, 3: int, 4: int, 5: int}  $previous
     * @param  array{0: string, 1: int, 2: int, 3: int, 4: int, 5: int}  $token
     */
    private static function startsLine(array $previous, array $token): bool
    {
        return $token[2] > $previous[2] + $previous[3] || $token[4] > $previous[5];
    }

    /**
     * Whether $token has to be treated as the first of a line. Errs on the side
     * of "yes": besides both ways of counting lines, the token after one that
     * spans several lines counts too.
     *
     * @param  array{0: string, 1: int, 2: int, 3: int, 4: int, 5: int}  $previous
     * @param  array{0: string, 1: int, 2: int, 3: int, 4: int, 5: int}  $token
     */
    private static function mayStartLine(array $previous, array $token): bool
    {
        return self::startsLine($previous, $token) || $previous[5] > $previous[4];
    }

    /**
     * Whether $token starts a line whichever way the lines are counted.
     *
     * @param  array{0: string, 1: int, 2: int, 3: int, 4: int, 5: int}  $previous
     * @param  array{0: string, 1: int, 2: int, 3: int, 4: int, 5: int}  $token
     */
    private static function startsLineForSure(array $previous, array $token): bool
    {
        return $token[2] > $previous[2] + $previous[3] && $token[4] > $previous[5];
    }

    /**
     * The input as Caddy's lexer tokenises it (lexer.next() in
     * caddyconfig/caddyfile/lexer.go, followed branch for branch), as a list of
     * [text, kind, line, line breaks, first text line, last text line]. "line"
     * and "line breaks" are what the lexer records for a token, the last two
     * are the lines of the input the token really sits on.
     *
     * Whitespace is any Unicode space, CR is ignored, "#" starts a comment only
     * at the start of a token, a double quote only quotes at the start of a
     * token, a backslash escapes a quote inside quotes and a line break outside
     * of them, and "<<MARKER" opens a heredoc. Backticks never get here (denied
     * as a substring).
     *
     * Null means Caddy would refuse the input, or the input ends with something
     * still open (a quote, a heredoc or its opening marker, an escape, a line
     * Caddy does not consider finished): what follows the input in the generated
     * config is the panel's next line, which would then be swallowed.
     *
     * @return list<array{0: string, 1: int, 2: int, 3: int, 4: int, 5: int}>|null
     */
    private static function tokens(string $value): ?array
    {
        // unicode.IsSpace: the remaining Unicode spaces separate tokens like " ".
        $value = preg_replace('/[\x{00A0}\x{1680}\x{2000}-\x{200A}\x{202F}\x{205F}\x{3000}]/u', ' ', $value);

        if ($value === null) {
            return null;
        }

        $tokens = [];
        $length = strlen($value);
        $offset = 0;
        $line = 1;
        $skippedLines = 0;
        $textLine = 1;

        while (true) {
            // ---- one lexer.next() call: read a single token ----
            $text = '';
            $tokenLine = $line;
            $firstTextLine = $textLine;
            $lastTextLine = $textLine;
            $quoted = false;
            $escaped = false;
            $comment = false;
            $inHeredoc = false;
            $heredocEscaped = false;
            $heredocMarker = '';

            while (true) {
                if ($offset >= $length) {
                    $opensHeredoc = ! $heredocEscaped && str_starts_with($text, '<<');

                    if ($quoted || $inHeredoc || $escaped || $opensHeredoc) {
                        return null;
                    }

                    if ($text !== '') {
                        $tokens[] = [$text, self::UNQUOTED, $tokenLine, 0, $firstTextLine, $lastTextLine];
                    }

                    // The line that follows the input has to be a new line for
                    // Caddy as well (after a heredoc with an empty body it is not).
                    $last = $tokens === [] ? null : $tokens[count($tokens) - 1];

                    if ($last !== null && $line + 1 + $skippedLines <= $last[2] + $last[3]) {
                        return null;
                    }

                    return $tokens;
                }

                $ch = $value[$offset++];
                $chLine = $textLine;

                if ($ch === "\n") {
                    $textLine++;
                }

                // Start of a heredoc: "<<MARKER" followed by a line break.
                if (! $quoted && ! $inHeredoc && ! $heredocEscaped && strlen($text) > 1 && $text[0] === '<' && $text[1] === '<') {
                    // A space means it is a regular token and not a heredoc.
                    if ($ch === ' ') {
                        $tokens[] = [$text, self::UNQUOTED, $tokenLine, 0, $firstTextLine, $lastTextLine];

                        break;
                    }

                    if ($ch === "\r") {
                        continue;
                    }

                    if ($ch === "\n") {
                        $heredocMarker = substr($text, 2);

                        if (preg_match('/\A[A-Za-z0-9_-]+\z/', $heredocMarker) !== 1) {
                            return null;
                        }

                        $inHeredoc = true;
                        $skippedLines++;
                        $text = '';

                        continue;
                    }

                    $text .= $ch;
                    $lastTextLine = $chLine;

                    continue;
                }

                // Inside a heredoc everything is literal up to the marker.
                if ($inHeredoc) {
                    $text .= $ch;

                    if ($ch === "\n") {
                        $skippedLines++;
                    }

                    if (str_ends_with($text, $heredocMarker)) {
                        $body = self::heredocBody($text, $heredocMarker);

                        if ($body === null) {
                            return null;
                        }

                        $line += $skippedLines;
                        $skippedLines = 0;
                        $tokens[] = [$body, self::HEREDOC, $tokenLine, substr_count($body, "\n") + 2, $firstTextLine, $chLine];

                        break;
                    }

                    continue;
                }

                if (! $escaped && $ch === '\\') {
                    $escaped = true;

                    continue;
                }

                if ($quoted) {
                    if ($escaped) {
                        // Everything is literal between quotes, only a quote is escaped.
                        if ($ch !== '"') {
                            $text .= '\\';
                        }
                        $escaped = false;
                    } elseif ($ch === '"') {
                        $tokens[] = [$text, self::QUOTED, $tokenLine, substr_count($text, "\n"), $firstTextLine, $chLine];

                        break;
                    }

                    if ($ch === "\n") {
                        $line += 1 + $skippedLines;
                        $skippedLines = 0;
                    }

                    $text .= $ch;

                    continue;
                }

                if ($ch === ' ' || $ch === "\t" || $ch === "\n" || $ch === "\r") {
                    if ($ch === "\r") {
                        continue;
                    }

                    if ($ch === "\n") {
                        // An escaped line break chains the next line onto this one.
                        if ($escaped) {
                            $skippedLines++;
                            $escaped = false;
                        } else {
                            $line += 1 + $skippedLines;
                            $skippedLines = 0;
                        }

                        $comment = false;
                    }

                    if ($text !== '') {
                        $tokens[] = [$text, self::UNQUOTED, $tokenLine, 0, $firstTextLine, $lastTextLine];

                        break;
                    }

                    continue;
                }

                if ($ch === '#' && $text === '') {
                    $comment = true;
                }

                if ($comment) {
                    continue;
                }

                if ($text === '') {
                    $tokenLine = $line;
                    $firstTextLine = $chLine;
                    $lastTextLine = $chLine;

                    if ($ch === '"') {
                        $quoted = true;

                        continue;
                    }
                }

                if ($escaped) {
                    // "\<" keeps "<<" from opening a heredoc.
                    if ($ch === '<') {
                        $heredocEscaped = true;
                    } else {
                        $text .= '\\';
                    }

                    $escaped = false;
                }

                $text .= $ch;
                $lastTextLine = $chLine;
            }
        }
    }

    /**
     * The text of a heredoc token (lexer.finalizeHeredoc): the indentation of
     * the closing marker is removed from every line. Null when a line does not
     * start with it, which Caddy refuses.
     */
    private static function heredocBody(string $raw, string $marker): ?string
    {
        $lastLineBreak = strrpos($raw, "\n");
        $contentLength = $lastLineBreak === false ? 0 : $lastLineBreak + 1;
        $padding = substr($raw, $contentLength, strlen($raw) - strlen($marker) - $contentLength);
        $lines = explode("\n", substr($raw, 0, $contentLength));
        array_pop($lines);

        $body = '';

        foreach ($lines as $lineText) {
            if ($lineText === '' || $lineText === "\r") {
                $body .= "\n";

                continue;
            }

            if (! str_starts_with($lineText, $padding)) {
                return null;
            }

            $body .= str_replace("\r", '', substr($lineText, strlen($padding)))."\n";
        }

        return str_ends_with($body, "\n") ? substr($body, 0, -1) : $body;
    }
}
