<?php

/**
 * This file is part of milpa/testing — isolated contract-testing fixtures for Milpa apps.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/testing
 */

declare(strict_types=1);

namespace Milpa\Testing;

/**
 * Shape-compatible immutable actor used by {@see TestApp::actingAsScopes()} when `milpa/auth` is
 * not installed in the host project.
 */
final readonly class TestActor
{
    /**
     * @param list<string>         $scopes
     * @param list<string>         $roles
     * @param array<string, mixed> $claims
     */
    public function __construct(
        public string $id,
        public array $scopes = [],
        public array $roles = [],
        public array $claims = [],
    ) {
    }

    public function hasScope(string $scope): bool
    {
        return \in_array('*', $this->scopes, true) || \in_array($scope, $this->scopes, true);
    }

    /** @param list<string> $scopes */
    public function hasAnyScope(array $scopes): bool
    {
        foreach ($scopes as $scope) {
            if ($this->hasScope($scope)) {
                return true;
            }
        }

        return false;
    }

    public function hasRole(string $role): bool
    {
        return \in_array($role, $this->roles, true);
    }
}
