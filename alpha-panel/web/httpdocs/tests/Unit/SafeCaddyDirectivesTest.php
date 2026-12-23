<?php

namespace Tests\Unit;

use App\Rules\SafeCaddyDirectives;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Each case is [strict policy, text, accepted]. The rejected ones were checked
 * against Caddy 2.11.9: the text reaches a blocked directive, a placeholder that
 * reads the environment or a file, or the site block around the import.
 */
class SafeCaddyDirectivesTest extends TestCase
{
    private const LEGIT_STRICT = <<<'CADDY'
# Security headers
header {
    Strict-Transport-Security "max-age=31536000; includeSubDomains"
    X-Content-Type-Options nosniff
    -Server
}
@blocked path /wp-login.php /xmlrpc.php
handle @blocked {
    abort
}
redir /old /new 301
rewrite /foo/* /bar{uri}
encode zstd gzip
basic_auth /admin/* {
    admin $2a$14$Zkx19XLiW6VYouLHR5NmfOFU0z2GTNmpkT/5qqR7hx4IjWJPDhjvG
}
request_body {
    max_size 100MB
}
handle_errors {
    rewrite * /error.html
}
try_files {path} /index.php?{query}
header Content-Security-Policy "default-src 'self'; script-src 'self' 'unsafe-inline'"
@notlocal not remote_ip 10.0.0.0/8 192.168.0.0/16
redir @notlocal "https://example.com{uri}" 302
header @blocked "X-Robots-Tag" "noindex"
CADDY;

    private const LEGIT_LENIENT = <<<'CADDY'
root * /var/www/vhosts/example.com/httpdocs/public
php_server
file_server
@ws {
    header Connection *Upgrade*
    header Upgrade websocket
}
reverse_proxy @ws 127.0.0.1:8080
handle /api/* {
    reverse_proxy node:3000 {
        header_up Host {host}
        transport http {
            read_timeout 60s
        }
    }
}
respond /health "ok" 200
@get expression {method} == "GET"
respond @get <<HTML
    <html><body style="margin: 0">{ }
    }</body></html>
    HTML 200
CADDY;

    #[DataProvider('cases')]
    public function test_it_reads_the_text_the_way_caddy_does(bool $strict, string $text, bool $accepted): void
    {
        $message = null;

        (new SafeCaddyDirectives($strict))->validate('content', $text, function (string $problem) use (&$message): void {
            $message ??= $problem;
        });

        $this->assertSame($accepted, $message === null, $message ?? 'The text was accepted.');
    }

    public function test_the_strict_policy_is_the_default(): void
    {
        $message = null;

        (new SafeCaddyDirectives)->validate('content', 'reverse_proxy docker-socket-proxy:2375', function (string $problem) use (&$message): void {
            $message = $problem;
        });

        $this->assertSame('The :attribute contains a blocked directive: reverse_proxy', $message);
    }

    /** @return array<string, array{bool, string, bool}> */
    public static function cases(): array
    {
        $nbsp = "\u{00A0}";
        $bom = "\u{FEFF}";

        return [
            'legit strict block' => [true, self::LEGIT_STRICT, true],
            // The header the panel itself writes into every custom.conf says "imported".
            'panel header of custom.conf' => [true, "# Custom Caddy directives — imported into this domain's server block.\n# The panel never overwrites this file.\n", true],
            'panel header and directives' => [true, "# Custom Caddy directives — imported into this domain's server block.\r\n# The panel never overwrites this file.\r\n".self::LEGIT_STRICT, true],
            'blocked word in a comment' => [true, "# do not import or exec anything here\nheader X-A 1 # executive summary\n", true],
            'blocked word in a comment lenient' => [false, "# import of the old settings\n".self::LEGIT_LENIENT, true],
            'import after a comment line' => [true, "# note\nimport /etc/frankenphp/Caddyfile", false],
            'import after a comment that ends in a backslash' => [true, "# note \\\nimport /etc/frankenphp/Caddyfile", false],
            'import behind a hash inside a token' => [true, "header X-A a#b\nimport /etc/frankenphp/Caddyfile", false],
            'import in a quoted value' => [true, 'header X-A "import"', false],
            'exec in a value' => [true, 'redir /executive /team 302', false],
            'environment in a comment' => [true, "# {\$HOME}\nheader X-A 1", false],
            'backtick in a comment' => [true, "# `x`\nheader X-A 1", false],
            'legit strict crlf+tabs' => [true, str_replace(["\n", '    '], ["\r\n", "\t"], self::LEGIT_STRICT), true],
            'legit strict trailing spaces' => [true, str_replace("\n", "  \n", self::LEGIT_STRICT), true],
            'legit lenient block' => [false, self::LEGIT_LENIENT, true],
            'legit lenient crlf' => [false, str_replace("\n", "\r\n", self::LEGIT_LENIENT), true],
            'lenient block in strict' => [true, self::LEGIT_LENIENT, false],
            'plain header' => [true, "header X-Frame-Options \"SAMEORIGIN\"\nheader Content-Security-Policy \"default-src 'self'; img-src *\"", true],
            'comment line' => [true, "# reverse_proxy docker-socket-proxy:2375\nheader X y", true],
            'trailing comment' => [true, 'header X y # reverse_proxy x', true],
            'strict reverse_proxy' => [true, 'reverse_proxy docker-socket-proxy:2375', false],
            'strict nested file_server' => [true, "handle {\n    file_server browse\n}", false],
            'quoted directive' => [true, '"reverse_proxy" docker-socket-proxy:2375', false],
            'quoted directive glued' => [true, '"reverse_proxy"x docker-socket-proxy:2375', false],
            'nbsp before directive' => [true, $nbsp.'reverse_proxy docker-socket-proxy:2375', false],
            'nbsp as separator' => [true, "header X y\n".$nbsp.$nbsp.'root'.$nbsp.'*'.$nbsp.'/', false],
            'lone CR inside name' => [true, "re\rverse_proxy docker-socket-proxy:2375", false],
            'lone CR line' => [true, "header X y\rroot * /", false],
            'lone CR in placeholder' => [true, "header X {e\rnv.HOME}", false],
            'bom' => [true, $bom.'reverse_proxy x', false],
            'vt' => [true, "header X y\x0Breverse_proxy x", false],
            'ff' => [true, "header X y\x0Creverse_proxy x", false],
            'nel' => [true, "header X y\u{0085}reverse_proxy x", false],
            'ls' => [true, "header X y\u{2028}reverse_proxy x", false],
            'env default trick' => [true, '{$X:root} * /', false],
            'env placeholder' => [true, 'header X-Leak {env.CF_API_TOKEN}', false],
            'file placeholder' => [true, 'header X-Leak {file./etc/shadow}', false],
            'vars root' => [true, 'vars root /', false],
            'route vars root' => [true, "route {\n    vars root /\n}", false],
            'quoted vars' => [true, "route {\n    \"vars\" root /\n}", false],
            'fs' => [true, 'fs other', false],
            'mercure' => [true, "mercure {\n    transport_url bolt:///var/www/vhosts/v/httpdocs/x.php\n    publisher_jwt k\n}", false],
            'cel inline' => [true, "@x expression ph(req, \"file./etc/passwd\") != \"\"\nabort @x", false],
            'cel shorthand quoted' => [true, "@x \"ph(req, \\\"env.HOME\\\") != \\\"\\\"\"\nabort @x", false],
            'cel shorthand heredoc' => [true, "@x <<CEL\nph(req, \"env.HOME\") != \"\"\nCEL\nabort @x", false],
            'cel shorthand continued' => [true, "@x \\\n\"ph(req, 'env.HOME') != ''\"\nabort @x", false],
            'cel block' => [true, "@x {\n    expression path('/a')\n}", false],
            'cel not inline' => [true, "@x not expression path('/a')", false],
            'cel not block' => [true, "@x {\n    not expression path('/a')\n}", false],
            'cel not not' => [true, "@x not not expression path('/a')", false],
            'cel quoted name in not' => [true, "@x not \"expression\" \"path('/a')\"", false],
            'cel not braces' => [true, "@x {\n    not {\n        expression path('/a')\n    }\n}", false],
            'file matcher inline' => [true, '@x file /etc/passwd', false],
            'file matcher block' => [true, "@x file {\n    root /\n    try_files /etc/shadow\n}", false],
            'vars matcher' => [true, '@x vars {http.request.host} a', false],
            'matcher path ok' => [true, "@x path /a /b\n@y not path /c\n@z {\n    not path /d\n    method GET\n}", true],
            'matcher use quoted arg' => [true, "@old path /old\nredir @old \"https://example.com/new\" 301", true],
            'matcher named like directive' => [true, "@reverse_proxy path /a\nheader @reverse_proxy X y", true],
            'templates' => [true, 'templates', false],
            'forward_auth' => [true, "forward_auth docker-socket-proxy:2375 {\n    uri /containers/json\n}", false],
            'coraza' => [true, "coraza_waf {\n    load_owasp_crs\n}", false],
            'log quoted' => [true, "\"log\" {\n    output file /var/www/vhosts/x\n}", false],
            'tls' => [true, 'tls internal', false],
            'extra closing brace' => [true, "header X y\n}\nevil.example.com {\n    redir https://evil\n}\n", false],
            'brace close then open' => [true, "}\nexample.org {\n    header X y\n", false],
            'unclosed block' => [true, "handle {\n    header X y\n", false],
            'tokens after close' => [true, "handle {\n    header X y\n} header Z w", false],
            'one line block' => [true, 'handle { header X y }', false],
            'brace on new line' => [true, "handle\n{\n    header X y\n}", false],
            'close after continuation' => [true, "handle {\n    header X y \\\n}\nheader Z w", false],
            'close not alone' => [true, "handle {\n    header X y }", false],
            'quoted brace' => [true, "header X \"{\"\n", false],
            'quoted open brace block' => [true, "handle \"{\"\n    header X y\n}", false],
            'heredoc brace arg' => [true, "header X <<EOT\n}\nEOT", false],
            'heredoc brace line' => [true, "header X y\n<<EOT\n}\nEOT\n", false],
            'heredoc directive name' => [true, "<<EOT\nreverse_proxy\nEOT localhost:9", false],
            'heredoc opaque arg' => [true, "header X <<EOT\nreverse_proxy x\n}\nEOT\n", true],
            'heredoc then directive' => [true, "header X <<EOT\nabc\nEOT\nreverse_proxy x", false],
            'heredoc unterminated' => [true, "header X <<EOT\nabc\n", false],
            'heredoc opener at end' => [true, 'header X <<EOT', false],
            'heredoc opener trailing space' => [true, "header X <<EOT \nreverse_proxy localhost:9\nheader Y EOT", false],
            'heredoc opener trailing space lenient' => [false, "header X <<EOT \nlog\nheader Y EOT", false],
            'heredoc bad marker' => [true, "header X <<E!T\nabc\nE!T\n", false],
            'heredoc bad padding' => [true, "header X <<EOT\nabc\n  EOT\n", false],
            'skipped line + quoted' => [true, "header X \\\n\"a\nb\" reverse_proxy localhost:9", false],
            'skipped line + heredoc' => [true, "header X \\\n<<EOT\na\nEOT reverse_proxy localhost:9", false],
            'after multiline quoted' => [true, "header X \"a\nb\" reverse_proxy", false],
            'continuation args' => [true, "header X y \\\n  z", true],
            'continuation then denied name' => [true, "header X y \\\nreverse_proxy x", false],
            'backslash then directive' => [true, "\\\nreverse_proxy x", false],
            'backslash space' => [true, 'reverse_proxy\\ x', false],
            'escaped quote start' => [true, '\\"reverse_proxy" x', true],
            'multiline quoted hides text' => [true, "header X \"a\nreverse_proxy x\"", true],
            'multiline quoted then directive' => [true, "header X \"a\nb\"\nreverse_proxy x", false],
            'trailing backslash' => [true, '@m path /x \\', false],
            'trailing backslash space mid' => [false, "@m path /x\\ \nheader X y", true],
            'trailing backslash after rtrim' => [true, "header X y\n@m path /x\\ \t", false],
            'trailing backslash in comment' => [true, 'header X y # c \\', false],
            'unterminated quote' => [true, 'header X "abc', false],
            'lone quote at end' => [true, 'header X "', false],
            'import' => [true, 'import /etc/caddy/x', false],
            'backtick' => [true, 'header X `a`', false],
            'nul' => [true, "header X a\0b", false],
            'invalid utf8' => [true, "header X \xC3\x28", false],
            'lenient log' => [false, "log {\n    output file /tmp/x\n}", false],
            'lenient quoted log' => [false, "\"log\" {\n    output file /tmp/x\n}", false],
            'lenient php' => [false, 'php', false],
            'lenient env' => [false, 'reverse_proxy {$UPSTREAM}', false],
            'lenient unbalanced' => [false, "reverse_proxy x\n}\nother.com {\n", false],
            'lenient vars ok' => [false, 'vars foo bar', true],
            'empty' => [true, '', true],
            'only comments' => [true, "# a\n# b\n", true],
            'only whitespace' => [true, "  \n\t\n", true],
        ];
    }
}
