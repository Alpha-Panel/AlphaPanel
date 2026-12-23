<?php

namespace Tests\Unit;

use App\Rules\SafeModSecurityRules;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Every rejected case below is a text the previous rule accepted and Coraza 3.8.1
 * (the engine coraza-caddy 2.6.2 builds in) evaluated as shown in the case name.
 */
class SafeModSecurityRulesTest extends TestCase
{
    #[DataProvider('accepted')]
    public function test_it_accepts_rules_that_only_inspect_the_request(string $rules): void
    {
        $this->assertNull($this->messageFor($rules));
        $this->assertTrue(SafeModSecurityRules::isSafe($rules));
    }

    #[DataProvider('rejected')]
    public function test_it_rejects_rules_that_reach_beyond_the_request(string $rules, string $expectedMessage): void
    {
        $this->assertSame($expectedMessage, $this->messageFor($rules));
        $this->assertFalse(SafeModSecurityRules::isSafe($rules));
    }

    public function test_nothing_to_check_is_safe(): void
    {
        $this->assertTrue(SafeModSecurityRules::isSafe(null));
        $this->assertTrue(SafeModSecurityRules::isSafe(''));
        $this->assertNull($this->messageFor(null));
    }

    /** @return array<string, array{string}> */
    public static function accepted(): array
    {
        return [
            'a single rule' => ['SecRule REQUEST_URI "@contains /health" "id:200001,phase:1,pass,nolog"'],
            'an action and a marker' => ["SecAction \"id:200002,phase:1,pass,nolog,setvar:tx.seen=1\"\nSecMarker END_APP"],
            'comments and blank lines' => ["# health check\n\n  # indented comment\nSecRule REQUEST_URI \"@streq /up\" \"id:200003,phase:1,pass\"\n"],
            'windows line endings' => ["SecRule ARGS \"@rx ^a\" \"id:200004,phase:2,deny\"\r\nSecMarker END\r\n"],
            'a rule continued on the next line' => ["SecRule ARGS \"@rx ^a\" \\\n    \"id:200005,phase:2,deny,status:403\""],
            'a chain limited to one host' => ["SecRule REQUEST_HEADERS:Host \"@streq example.com\" \"id:200006,phase:1,deny,chain\"\nSecRule REQUEST_URI \"@beginsWith /private\" \"t:none\""],
            'removing a rule for one path' => ['SecRule REQUEST_URI "@beginsWith /api" "id:200007,phase:1,pass,nolog,ctl:ruleRemoveById=942100"'],
            'a message with Turkish capitals' => ["SecRule ARGS \"@contains x\" \"id:200008,phase:2,deny,msg:'İstek KURALA takıldı'\""],
            'a message that says evaluate' => ["SecRule ARGS \"@contains x\" \"id:200009,phase:2,deny,msg:'evaluate the valuable input'\""],
            'the phrase operator' => ['SecRule ARGS "@pm select union" "id:200010,phase:2,deny"'],
        ];
    }

    /** @return array<string, array{string, string}> */
    public static function rejected(): array
    {
        $directive = fn (string $name): string => "The rules contains a blocked directive: {$name}";
        $action = fn (string $name): string => "The rules contains a blocked action: {$name}";
        $characters = 'The rules contains invalid characters.';
        $rule = 'SecAction "id:1,phase:1,pass,nolog"';

        return [
            'engine switched off' => ['SecRuleEngine Off', $directive('secruleengine')],
            'audit log written to a chosen file' => ['SecAuditLog /srv/vhosts/example.com/httpdocs/x.php', $directive('secauditlog')],
            'rules fetched from a URL' => ['SecRemoteRules key https://example.com/rules', $directive('secremoterules')],
            'another file included' => ['Include /etc/passwd', $directive('include')],
            'directive after a form feed (Go trims it, PHP does not)' => ["{$rule}\n\fSecRuleEngine Off", $characters],
            'directive after a no-break space' => ["{$rule}\n\u{00A0}SecRuleEngine Off", $characters],
            'directive after a line separator' => ["{$rule}\u{2028}SecRuleEngine Off", $characters],
            'directive after a lone carriage return' => ["{$rule}\rSecRuleEngine Off", $characters],
            'NUL byte' => ["{$rule}\0", $characters],
            'text that is not UTF-8' => ["{$rule}\n# \xC3\x28", $characters],
            'directive spelled with a dotted capital I (Go lowers it to i)' => ["SecRuleEng\u{0130}ne Off", $directive('secruleengine')],
            'tab instead of the space after the directive' => ["SecRule\tARGS \"@rx a\" \"id:1,deny\"", $directive("secrule\targs")],
            'program run on every request' => ['SecRule REQUEST_URI "@inspectFile /srv/vhosts/example.com/httpdocs/x.sh" "id:1,phase:1,pass,nolog"', $action('inspectfile')],
            'operator name joined by a continuation' => ["SecRule ARGS \"@inspect\\\nFile /srv/x.sh\" \"id:1,phase:1,pass\"", $action('inspectfile')],
            'file read when the rule loads' => ['SecRule ARGS "@pmFromFile /etc/shadow" "id:1,phase:2,deny"', $action('fromfile')],
            'file read, short operator name' => ['SecRule ARGS "!@pmf /etc/shadow" "id:1,phase:2,deny"', $action('@pmf')],
            'address list read from a file' => ['SecRule REMOTE_ADDR "@ipMatchF /etc/hosts" "id:1,phase:1,deny"', $action('@ipmatchf')],
            'schema read from a file' => ['SecRule REQUEST_BODY "@validateSchema /etc/x.json" "id:1,phase:2,deny"', $action('@validateschema')],
            'DNS lookup on every request' => ['SecRule REMOTE_ADDR "@rbl example.org" "id:1,phase:1,deny"', $action('@rbl')],
            'process environment changed' => ['SecAction "id:1,phase:1,pass,setenv:LD_PRELOAD=/srv/x.so"', $action('setenv')],
            'engine switched off by an action' => ['SecAction "id:1,phase:1,pass,nolog,ctl:ruleEngine=Off"', $action('ctl:ruleengine')],
            'the same with a space after the colon' => ['SecAction "id:1,phase:1,pass,nolog,ctl: ruleEngine=Off"', $action('ctl:ruleengine')],
            'the same with a quoted value' => ["SecAction \"id:1,phase:1,pass,nolog,ctl:'auditEngine=Off'\"", $action('ctl:auditengine')],
            'backtick block' => ["SecAction `\nid:1,pass\n`", $action('`')],
            'last line left unfinished' => ['SecRule ARGS "@rx a" "id:1,deny" \\', 'The rules ends with an unfinished line.'],
        ];
    }

    private function messageFor(mixed $rules): ?string
    {
        $message = null;

        (new SafeModSecurityRules)->validate('rules', $rules, function (string $text) use (&$message): void {
            $message = str_replace(':attribute', 'rules', $text);
        });

        return $message;
    }
}
