<?php

namespace Tests\Unit;

use App\Models\User;
use App\Rules\AdminOnlyField;
use Mockery;
use Tests\TestCase;

class AdminOnlyFieldTest extends TestCase
{
    public function test_an_administrator_may_change_the_value(): void
    {
        $this->assertTrue($this->passes($this->user(admin: true), stored: 'header X a', submitted: 'reverse_proxy app:3000'));
        $this->assertTrue($this->passes($this->user(admin: true), stored: false, submitted: true));
    }

    public function test_anyone_else_may_only_send_back_what_is_stored(): void
    {
        $user = $this->user(admin: false);

        $this->assertTrue($this->passes($user, stored: "header X a\nheader Y b", submitted: "header X a\nheader Y b"));
        $this->assertFalse($this->passes($user, stored: "header X a\nheader Y b", submitted: "header X a\nreverse_proxy app:3000"));
        $this->assertFalse($this->passes($user, stored: null, submitted: 'reverse_proxy app:3000'));
    }

    public function test_line_endings_and_surrounding_white_space_are_not_a_change(): void
    {
        $user = $this->user(admin: false);

        $this->assertTrue($this->passes($user, stored: "header X a\nheader Y b", submitted: "header X a\r\nheader Y b\r\n"));
        $this->assertTrue($this->passes($user, stored: "  header X a\n", submitted: 'header X a'));
        $this->assertTrue($this->passes($user, stored: null, submitted: ''));
    }

    public function test_a_switch_is_compared_as_a_switch(): void
    {
        $user = $this->user(admin: false);

        foreach ([false, 0, '0', 'false', 'off'] as $off) {
            $this->assertTrue($this->passes($user, stored: false, submitted: $off));
            $this->assertFalse($this->passes($user, stored: true, submitted: $off));
        }

        foreach ([true, 1, '1', 'true', 'on'] as $on) {
            $this->assertTrue($this->passes($user, stored: true, submitted: $on));
            $this->assertFalse($this->passes($user, stored: false, submitted: $on));
        }
    }

    public function test_a_request_without_a_user_is_not_an_administrator(): void
    {
        $this->assertFalse($this->passes(null, stored: false, submitted: true));
    }

    private function user(bool $admin): User
    {
        $user = Mockery::mock(User::class);
        $user->shouldReceive('isAdmin')->andReturn($admin);

        return $user;
    }

    private function passes(?User $user, mixed $stored, mixed $submitted): bool
    {
        $passes = true;

        (new AdminOnlyField($user, $stored))->validate('field', $submitted, function () use (&$passes): void {
            $passes = false;
        });

        return $passes;
    }
}
