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
use ReflectionMethod;
use ReflectionObject;
use Throwable;

/**
 * Bridges duck-typed actors, optional `milpa/auth` classes, fail-closed operation authorization
 * (scopes and permissions), and {@see InvocationContext} attribution for {@see \Milpa\Testing\TestApp}.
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
        if (property_exists($actorOrContext, 'actor') && self::publicMethod($actorOrContext, 'isAuthenticated') !== null) {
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
     * Enforces declared operation scopes (ANY-of, matching runtime policy gates) or permission
     * fail-closed against `$auth`, returning a refusal payload when denied or `null` when permitted.
     *
     * @return array<string, mixed>|null
     */
    public static function checkOperationAuthorization(Operation $operation, mixed $auth): ?array
    {
        if ($operation->scopes === [] && $operation->permission === null) {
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

        if ($operation->permission !== null) {
            return self::checkPermission($operation, $operation->permission, $auth);
        }

        foreach ($operation->scopes as $scope) {
            if (self::invokeBool($auth, 'hasScope', [$scope])) {
                return null;
            }
        }

        return self::scopeDeniedRefusal($operation);
    }

    /**
     * Constructs a verified {@see InvocationContext} from an authenticated `$auth` context, or
     * returns `null` when unauthenticated or lacking a non-empty normalized actor id.
     */
    public static function invocationContext(mixed $auth, string $operationName, string $surface): ?InvocationContext
    {
        if (!self::isAuthenticated($auth)) {
            return null;
        }

        $actor = get_object_vars($auth)['actor'] ?? null;
        $rawId = \is_object($actor) ? (get_object_vars($actor)['id'] ?? null) : null;
        $actorId = \is_string($rawId) ? self::normalizeActorId($rawId) : null;
        if ($actorId === null) {
            return null;
        }

        return new InvocationContext(
            actor: $actorId,
            verified: true,
            channel: $surface,
            authorizationId: $operationName,
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function checkPermission(Operation $operation, string $permission, object $auth): ?array
    {
        $parsed = self::parsePermission($permission);
        if ($parsed !== null) {
            [$resource, $action, $namespace] = $parsed;
            $allowed = self::publicMethod($auth, 'can') !== null
                ? self::invokeBool($auth, 'can', [$resource, $action, $namespace])
                : self::invokeBool($auth, 'hasScope', [$permission]);
            if ($allowed) {
                return null;
            }
        }

        return [
            'ok' => false,
            'error' => \sprintf("Permission '%s' is required for operation '%s'.", $permission, $operation->name),
            'errorCode' => 'permission_denied',
            'code' => 'permission_denied',
            'permission' => $permission,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function scopeDeniedRefusal(Operation $operation): array
    {
        if (\count($operation->scopes) === 1) {
            $scope = $operation->scopes[0];

            return [
                'ok' => false,
                'error' => \sprintf("Scope '%s' is required for operation '%s'.", $scope, $operation->name),
                'errorCode' => 'scope_denied',
                'code' => 'scope_denied',
                'scope' => $scope,
                'scopes' => $operation->scopes,
            ];
        }

        return [
            'ok' => false,
            'error' => \sprintf(
                "One of scopes [%s] is required for operation '%s'.",
                implode(', ', $operation->scopes),
                $operation->name,
            ),
            'errorCode' => 'scope_denied',
            'code' => 'scope_denied',
            'scopes' => $operation->scopes,
        ];
    }

    /**
     * Parses `{namespace}.{resource}:{action}` or `{resource}:{action}` strictly, returning `null`
     * on any malformed or empty segment (matching `Milpa\Auth\Permission::parse()`).
     *
     * @return array{0: string, 1: string, 2: ?string}|null
     */
    private static function parsePermission(string $permission): ?array
    {
        if (preg_match('/\A([^\s.:]+(?:\.[^\s.:]+)*):([^\s:]+)\z/', $permission, $matches) !== 1) {
            return null;
        }

        $left = $matches[1];
        $action = $matches[2];
        $dot = strrpos($left, '.');

        return $dot === false
            ? [$left, $action, null]
            : [substr($left, $dot + 1), $action, substr($left, 0, $dot)];
    }

    private static function normalizeActorId(string $rawId): ?string
    {
        $trimmed = trim($rawId);
        if ($trimmed === '') {
            return null;
        }

        if (str_starts_with($trimmed, 'actor:')) {
            $suffix = trim(substr($trimmed, 6));

            return $suffix === '' ? null : 'actor:' . $suffix;
        }

        return 'actor:' . $trimmed;
    }

    /**
     * @phpstan-assert-if-true object $auth
     */
    private static function isAuthenticated(mixed $auth): bool
    {
        return \is_object($auth) && self::invokeBool($auth, 'isAuthenticated');
    }

    private static function publicMethod(object $target, string $name): ?ReflectionMethod
    {
        $ref = new ReflectionObject($target);
        if (!$ref->hasMethod($name)) {
            return null;
        }
        $method = $ref->getMethod($name);

        return $method->isPublic() && !$method->isStatic() ? $method : null;
    }

    /**
     * @param list<mixed> $args
     */
    private static function invokeBool(object $target, string $methodName, array $args = []): bool
    {
        $method = self::publicMethod($target, $methodName);
        if ($method === null) {
            return false;
        }

        try {
            return $method->invokeArgs($target, $args) === true;
        } catch (Throwable) {
            return false;
        }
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
