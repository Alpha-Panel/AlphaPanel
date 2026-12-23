<?php

namespace Tests\Unit;

use App\Http\Requests\UpdateDjangoAppRequest;
use App\Models\Domain;
use App\Models\DomainDjangoApp;
use App\Models\FtpUser;
use App\Rules\SupervisorEnvValue;
use App\Services\DjangoAppService;
use App\Services\PortainerService;
use Illuminate\Support\Facades\Validator;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * supervisord has no escape on its environment= line, and one line it cannot
 * read stops it from loading the programs of every site. What is accepted here
 * was compared, value by value, with what supervisord's own parser reads back.
 */
class SupervisorEnvValueTest extends TestCase
{
    /** @return array<string, array{string, string}> value, and how it is written */
    public static function valuesThatAreKept(): array
    {
        return [
            'a word' => ['production', '"production"'],
            'spaces, commas and equals signs' => ['a, b = c', '"a, b = c"'],
            'a single quote' => ["it's", '"it\'s"'],
            'double quotes inside' => ['say "hi" twice', '\'say "hi" twice\''],
            'json' => ['{"debug": false, "hosts": ["a", "b"]}', '\'{"debug": false, "hosts": ["a", "b"]}\''],
            'a percent sign' => ['100%', '"100%%"'],
            'something supervisord would expand' => ['%(ENV_HOME)s', '"%%(ENV_HOME)s"'],
            'a backslash, which escapes nothing' => ['C:\\dir\\', '"C:\\dir\\"'],
            'a colour' => ['#fff', '"#fff"'],
            'semicolons with no space before them' => ['a;b; c', '"a;b; c"'],
            'a url' => ['postgres://u:p@db:5432/x?sslmode=require#frag', '"postgres://u:p@db:5432/x?sslmode=require#frag"'],
            'a generated secret' => ['x!@$%^&*(-_=+)', '"x!@$%%^&*(-_=+)"'],
            'other alphabets' => ['İstanbul şehri 日本', '"İstanbul şehri 日本"'],
            'spaces at the ends' => [' padded ', '" padded "'],
        ];
    }

    /** @return array<string, array{string}> */
    public static function valuesThatAreRefused(): array
    {
        return [
            'both kinds of quote' => ['say "it\'s"'],
            'the old escape, which supervisord does not know' => ['a",PATH=/tmp/x,B="c\''],
            'a quote at the start' => ['"quoted" value'],
            'a quote at the end' => ['value "quoted"'],
            'a single quote at the end' => ["value 'quoted'"],
            'a semicolon after a space' => ['a ; b'],
            'a hash after a space' => ['p4ss #1'],
            'a hash after a no-break space' => ["a\u{00A0}#b"],
            'a semicolon after an ideographic space' => ["a\u{3000};b"],
            'a semicolon after a line separator' => ["a\u{2028};b"],
            'a tab' => ["a\tb"],
            'a line break' => ["a\nb"],
            'a carriage return' => ["a\rb"],
            'a null byte' => ["a\0b"],
            'a next-line control' => ["a\u{0085}b"],
            'the directory of the config file' => ['%(here)s/run'],
            'bytes that are not text' => ["caf\xE9"],
        ];
    }

    #[DataProvider('valuesThatAreKept')]
    public function test_a_value_that_supervisord_reads_back_is_accepted_and_written(string $value, string $written): void
    {
        $this->assertNull(SupervisorEnvValue::problemWith($value));
        $this->assertSame($written, SupervisorEnvValue::quote($value));
        $this->assertFalse($this->validating($value)->fails());
    }

    #[DataProvider('valuesThatAreRefused')]
    public function test_a_value_that_supervisord_would_not_read_back_is_refused(string $value): void
    {
        $this->assertNotNull(SupervisorEnvValue::problemWith($value));

        $validator = $this->validating($value);

        $this->assertTrue($validator->fails());
        $this->assertStringContainsString('SECRET_NOTE', $validator->errors()->first('env.0.value'));
    }

    public function test_a_value_of_nothing_but_a_line_break_is_refused_too(): void
    {
        $this->assertTrue($this->validating("\n")->fails());
        $this->assertTrue($this->validating(" \t ")->fails());
        $this->assertFalse($this->validating('')->fails());
        $this->assertFalse($this->validating(null)->fails());
        $this->assertFalse($this->validating('   ')->fails());
    }

    public function test_a_saved_value_that_cannot_be_written_is_left_out_of_the_line(): void
    {
        $conf = $this->confWith([
            'BEFORE' => 'kept',
            'BOTH' => 'say "it\'s"',
            'COMMENT' => 'p4ss #1',
            'BREAK' => "a\nprogram injected",
            'HERE' => '%(here)s',
            'AFTER' => 'kept "too"!',
        ]);

        $this->assertStringContainsString('PYTHONUNBUFFERED="1",BEFORE="kept",AFTER=\'kept "too"!\'', $conf);

        foreach (['BOTH', 'COMMENT', 'BREAK', 'HERE', 'injected', '\\"'] as $absent) {
            $this->assertStringNotContainsString($absent, $conf);
        }

        // One program, and nothing that a value could have added to it.
        $this->assertSame(1, substr_count($conf, '[program:'));
        $this->assertSame(1, substr_count($conf, 'environment='));
        $this->assertSame(15, substr_count($conf, "\n"));
    }

    public function test_a_saved_value_in_quotes_is_still_written_as_it_was(): void
    {
        // supervisord drops the quotes at the ends of what it reads. It did so
        // before as well, so an app that runs with such a value keeps running.
        $conf = $this->confWith(['SINGLE' => "'abc'", 'DOUBLE' => '"abc"']);

        $this->assertStringContainsString('SINGLE="\'abc\'",DOUBLE=\'"abc"\'', $conf);
    }

    private function validating(?string $value): \Illuminate\Validation\Validator
    {
        return Validator::make(
            ['env' => [['key' => 'SECRET_NOTE', 'value' => $value]]],
            ['env.*.value' => (new UpdateDjangoAppRequest)->rules()['env.*.value']],
        );
    }

    /** @param array<string, string> $env */
    private function confWith(array $env): string
    {
        $domain = new Domain(['fqdn' => 'example.com']);
        $domain->setRelation('ftpUser', new FtpUser(['username' => 'exampleuser']));

        $app = new DomainDjangoApp([
            'enabled' => true,
            'server_type' => 'wsgi',
            'app_module' => 'mysite.wsgi:application',
            'workers' => 3,
            'timeout' => 30,
            'project_dir' => 'httpdocs',
            'venv_dir' => 'venv',
            'python_version' => 'system',
            'package_manager' => 'auto',
            'allow_migrate' => true,
            'env' => $env,
        ]);
        $app->setRelation('domain', $domain);

        return (new DjangoAppService(Mockery::mock(PortainerService::class)))->buildConf($app);
    }
}
