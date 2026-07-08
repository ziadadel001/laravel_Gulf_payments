<?php

declare(strict_types=1);

namespace Gulf\Payments\Tests\Support;

use Illuminate\Contracts\Auth\Authenticatable;

/**
 * A minimal, DB-free Authenticatable stand-in for exercising an 'auth'-gated
 * route in tests (see tests/Feature/StatusEndpointTest.php) without needing a
 * real users table/model.
 */
final class FakeAuthenticatable implements Authenticatable
{
    public function getAuthIdentifierName(): string
    {
        return 'id';
    }

    public function getAuthIdentifier(): mixed
    {
        return 1;
    }

    public function getAuthPasswordName(): string
    {
        return 'password';
    }

    public function getAuthPassword(): string
    {
        return '';
    }

    public function getRememberToken(): ?string
    {
        return null;
    }

    public function setRememberToken($value): void {}

    public function getRememberTokenName(): string
    {
        return '';
    }
}
