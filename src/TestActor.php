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

    /**
     * Whether this test actor holds `$scope` (or the explicit `*` wildcard).
     */
    public function hasScope(string $scope): bool
    {
        return \in_array('*', $this->scopes, true) || \in_array($scope, $this->scopes, true);
    }

    /**
     * Whether this test actor holds at least one scope in `$scopes`.
     *
     * @param list<string> $scopes
     */
    public function hasAnyScope(array $scopes): bool
    {
        foreach ($scopes as $scope) {
            if ($this->hasScope($scope)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether this test actor holds role `$role`.
     */
    public function hasRole(string $role): bool
    {
        return \in_array($role, $this->roles, true);
    }
}
