<?php

namespace Tests;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    /** A user with the given role and (unless $twoFactor is false) confirmed 2FA. */
    protected function userWithRole(Role $role, bool $twoFactor = true): User
    {
        $factory = User::factory()->state(['role' => $role]);

        return ($twoFactor ? $factory->withTwoFactor() : $factory)->create();
    }
}
