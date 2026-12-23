<?php

namespace Tests\Unit;

use App\Http\Requests\PhpSettingsRequest;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * error_reporting and disable_functions each become one line of a PHP-FPM
 * pool file. The rules take one way of writing them; what means the same is
 * brought into that form first, and nothing that could add a line gets through.
 */
class PhpSettingsRequestTest extends TestCase
{
    /** @return array<string, array{array<string, mixed>, array<string, mixed>}> */
    public static function acceptedValues(): array
    {
        return [
            'constants in lower case' => [['error_reporting' => 'e_all & ~e_notice'], ['error_reporting' => 'E_ALL & ~E_NOTICE']],
            'minus one' => [['error_reporting' => '-1'], ['error_reporting' => 'E_ALL']],
            'minus one as a number' => [['error_reporting' => -1], ['error_reporting' => 'E_ALL']],
            'a number' => [['error_reporting' => 32767], ['error_reporting' => '32767']],
            'spaces around and inside' => [['error_reporting' => "  E_ALL  &\t~E_DEPRECATED "], ['error_reporting' => 'E_ALL & ~E_DEPRECATED']],
            'functions separated by spaces' => [['disable_functions' => 'exec system  passthru'], ['disable_functions' => 'exec,system,passthru']],
            'functions on lines' => [['disable_functions' => "exec\r\nsystem\npassthru"], ['disable_functions' => 'exec,system,passthru']],
            'a trailing comma' => [['disable_functions' => 'exec, system,'], ['disable_functions' => 'exec,system']],
            'a function named twice' => [['disable_functions' => 'exec,exec,system'], ['disable_functions' => 'exec,system']],
            'only separators' => [['disable_functions' => " ,\n, "], ['disable_functions' => null]],
            'nothing' => [['disable_functions' => null], ['disable_functions' => null]],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $expected
     */
    #[DataProvider('acceptedValues')]
    public function test_a_value_written_another_way_is_accepted_in_one_form(array $input, array $expected): void
    {
        [$data, $errors] = $this->validate($input);

        $this->assertSame([], $errors);
        foreach ($expected as $field => $value) {
            $this->assertSame($value, $data[$field]);
        }
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function refusedValues(): array
    {
        return [
            'a second directive' => [['error_reporting' => "E_ALL\nphp_admin_value[open_basedir] = /"]],
            'an assignment' => [['error_reporting' => 'E_ALL = 1']],
            'a quote' => [['error_reporting' => 'E_ALL"']],
            'a comment' => [['error_reporting' => 'E_ALL ; x']],
            'another negative number' => [['error_reporting' => '-2']],
            'an array' => [['error_reporting' => ['E_ALL']]],
            'a directive among the functions' => [['disable_functions' => "exec\nphp_admin_value[open_basedir]=/"]],
            'a bracket among the functions' => [['disable_functions' => 'exec,system[]']],
            'an assignment among the functions' => [['disable_functions' => 'exec,a=b']],
            'functions as an array' => [['disable_functions' => ['exec']]],
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    #[DataProvider('refusedValues')]
    public function test_a_value_that_is_more_than_a_setting_is_refused(array $input): void
    {
        [, $errors] = $this->validate($input);

        $this->assertSame(array_keys($input), $errors);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{array<string, mixed>, list<string>}
     */
    private function validate(array $input): array
    {
        $request = new class extends PhpSettingsRequest
        {
            public function normalise(): void
            {
                $this->prepareForValidation();
            }
        };
        $request->merge(['error_reporting' => 'E_ALL', ...$input]);
        $request->normalise();

        $validator = Validator::make(
            $request->all(),
            Arr::only($request->rules(), ['error_reporting', 'disable_functions']),
        );

        return [$request->all(), $validator->errors()->keys()];
    }
}
