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

namespace Milpa\Testing\Internal;

use Milpa\Command\InvocationContext;
use Milpa\Command\Operation;
use Milpa\Testing\TestActor;
use Milpa\Testing\TestAuthContext;

/**
 * Bridges duck-typed actors, optional `milpa/auth` classes, fail-closed operation scope checks,
 * and {@see InvocationContext} attribution for {@see \Milpa\Testing\TestApp}.
 *
 * @internal
 */
final class TestAuthBridge
{
    private const AUTH_CONTEXT_CLASS = 'Milpa\\Auth\\AuthContext';
    private const ACTOR_CLASS = 'Milpa\\Auth\\Actor';
    private const ACTOR_TYPE_CLASS = 'Milpa\\Auth\\ActorType';

    /**
     * Normalizes an actor or already-wrapped auth context into a `milpa.auth` context object.
     */
    public static function fromActorOrContext(object $actorOrContext): object
    {
        if (property_exists($actorOrContext, 'actor') && method_exists($actorOrContext, 'isAuthenticated')) {
            return $actorOrContext;
        }

        return self::tryMilpaAuthContext($actorOrContext) ?? new TestAuthContext($actorOrContext);
    }

    /**
     * Builds an authenticated context for user `$id` with `$scopes`, `$roles`, and `$claims`.
     *
     * @param list<string>         $scopes
     * @param list<string>         $roles
     * @param array<string, mixed> $claims
     */
    public static function fromScopes(string $id, array $scopes, array $roles = [], array $claims = []): object
    {
        return self::tryMilpaAuthScopes($id, $scopes, $roles, $claims)
            ?? new TestAuthContext(new TestActor($id, $scopes, $roles, $claims));
    }

    /**
     * Enforces declared operation scopes fail-closed against `$auth`, returning a refusal payload
     * when authentication or any required scope is missing, or `null` when permitted.
     *
     * @return array<string, mixed>|null
     */
    public static function checkOperationScopes(Operation $operation, mixed $auth): ?array
    {
        if ($operation->scopes === []) {
            return null;
        }

        if (!self::isAuthenticated($auth)) {
            return [
                'ok' => false,
                'error' => \sprintf("Authentication is required for operation '%s'.", $operation->name),
                'errorCode' => 'unauthenticated',
                'code' => 'unauthenticated',
            ];
        }

        foreach ($operation->scopes as $scope) {
            if (!self::hasScope($auth, $scope)) {
                return [
                    'ok' => false,
                    'error' => \sprintf("Scope '%s' is required for operation '%s'.", $scope, $operation->name),
                    'errorCode' => 'scope_denied',
                    'code' => 'scope_denied',
                    'scope' => $scope,
                ];
            }
        }

        return null;
    }

    /**
     * Constructs a verified {@see InvocationContext} from an authenticated `$auth` context, or
     * returns `null` when unauthenticated or lacking a non-empty string actor id.
     */
    public static function invocationContext(mixed $auth, string $operationName, string $surface): ?InvocationContext
    {
        if (!self::isAuthenticated($auth)) {
            return null;
        }

        $actor = get_object_vars($auth)['actor'] ?? null;
        $actorId = \is_object($actor) ? (get_object_vars($actor)['id'] ?? null) : null;
        if (!\is_string($actorId) || $actorId === '') {
            return null;
        }

        return new InvocationContext(
            actor: str_starts_with($actorId, 'actor:') ? $actorId : 'actor:' . $actorId,
            verified: true,
            channel: $surface,
            authorizationId: $operationName,
        );
    }

    /**
     * @phpstan-assert-if-true object $auth
     */
    private static function isAuthenticated(mixed $auth): bool
    {
        if (!\is_object($auth)) {
            return false;
        }
        $check = [$auth, 'isAuthenticated'];

        return \is_callable($check) && method_exists($auth, 'isAuthenticated') && $check() === true;
    }

    private static function hasScope(object $auth, string $scope): bool
    {
        $check = [$auth, 'hasScope'];

        return \is_callable($check) && method_exists($auth, 'hasScope') && $check($scope) === true;
    }

    /**
     * Bridges an installed `Milpa\Auth\Actor` to `Milpa\Auth\AuthContext` without requiring `milpa/auth`.
     *
     * @codeCoverageIgnore
     */
    private static function tryMilpaAuthContext(object $actor): ?object
    {
        $actorClass = self::ACTOR_CLASS;
        if (!class_exists($actorClass) || !$actor instanceof $actorClass) {
            return null;
        }

        return self::authenticatedMilpaContext($actor);
    }

    /**
     * Bridges scope-based testing to real `Milpa\Auth\AuthContext` + `Actor` when `milpa/auth` is installed.
     *
     * @param list<string>         $scopes
     * @param list<string>         $roles
     * @param array<string, mixed> $claims
     *
     * @codeCoverageIgnore
     */
    private static function tryMilpaAuthScopes(string $id, array $scopes, array $roles, array $claims): ?object
    {
        $actorClass = self::ACTOR_CLASS;
        $actorTypeClass = self::ACTOR_TYPE_CLASS;
        if (!class_exists(self::AUTH_CONTEXT_CLASS) || !class_exists($actorClass) || !enum_exists($actorTypeClass)) {
            return null;
        }
        $userCase = \constant($actorTypeClass . '::User');
        $actor = new $actorClass($id, $userCase, $scopes, $claims, $roles);

        return self::authenticatedMilpaContext($actor);
    }

    /**
     * Wraps a `Milpa\Auth\Actor` via `Milpa\Auth\AuthContext::authenticated()` when available.
     *
     * @codeCoverageIgnore
     */
    private static function authenticatedMilpaContext(object $actor): ?object
    {
        if (!class_exists(self::AUTH_CONTEXT_CLASS)) {
            return null;
        }
        /** @var callable(object): object $factory */
        $factory = [self::AUTH_CONTEXT_CLASS, 'authenticated'];

        return $factory($actor);
    }
}
