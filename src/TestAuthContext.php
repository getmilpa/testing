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
 * Shape-compatible authenticated context attached under `milpa.auth` by {@see TestApp::actingAs()}
 * and {@see TestApp::actingAsScopes()} when `milpa/auth` is not installed.
 */
final readonly class TestAuthContext
{
    public function __construct(
        public object $actor,
    ) {
    }

    /**
     * Whether this test auth context represents an authenticated request (always true).
     */
    public function isAuthenticated(): bool
    {
        return true;
    }

    /**
     * Whether the wrapped actor holds `$scope` (or the explicit `*` wildcard).
     */
    public function hasScope(string $scope): bool
    {
        if ($this->actor instanceof TestActor) {
            return $this->actor->hasScope($scope);
        }
        $vars = get_object_vars($this->actor);
        $rawScopes = $vars['scopes'] ?? null;
        $scopes = \is_array($rawScopes) && array_is_list($rawScopes) ? $rawScopes : [];

        return \in_array('*', $scopes, true) || \in_array($scope, $scopes, true);
    }

    /**
     * Whether the wrapped actor holds at least one scope in `$scopes`.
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
}
