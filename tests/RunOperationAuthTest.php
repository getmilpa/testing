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

namespace Milpa\Testing\Tests;

use Milpa\Command\InvocationContext;
use Milpa\Testing\TestApp;
use Milpa\Testing\Tests\Fixtures\OperationCallRecorder;
use Milpa\Testing\Tests\Fixtures\ScopedOperationsPlugin;
use PHPUnit\Framework\TestCase;

final class RunOperationAuthTest extends TestCase
{
    /**
     * @return array{TestApp, OperationCallRecorder}
     */
    private function bootApp(): array
    {
        $recorder = new OperationCallRecorder();
        $app = TestApp::boot(
            plugins: [ScopedOperationsPlugin::class],
            services: [ScopedOperationsPlugin::RECORDER_SERVICE => $recorder],
        );

        return [$app, $recorder];
    }

    public function testMissingScopeRefusesWithScopeDeniedAndNeverRunsHandler(): void
    {
        [$app, $recorder] = $this->bootApp();
        $app->events()->reset();

        $outcome = $app->actingAsScopes('u1', ['items:read'])
            ->runOperation('items:create', ['name' => 'Alpha']);

        self::assertTrue($outcome->succeeded());
        self::assertFalse($outcome->failed());
        self::assertNull($outcome->exception);
        self::assertGreaterThanOrEqual(0.0, $outcome->durationMs);

        $outcome
            ->assertRefused('scope_denied')
            ->assertResultPath('errorCode', 'scope_denied')
            ->assertResultPath('code', 'scope_denied')
            ->assertResultPath('scope', 'items:write')
            ->assertResultPath('scopes', ['items:write'])
            ->assertResultPath('error', "Scope 'items:write' is required for operation 'items:create'.");

        self::assertSame([], $recorder->calls, 'Refused operation handler must never execute.');
        $app->events()->assertNotDispatched('items.created');
        $app->events()->assertNotDispatched('operation.executing');
        $app->events()->assertNotDispatched('operation.executed');
    }

    public function testGrantedScopeSucceedsAndSuppliesVerifiedInvocationContext(): void
    {
        [$app, $recorder] = $this->bootApp();

        $app->actingAsScopes('u1', ['items:write'])
            ->runOperation('items:create', ['name' => 'Alpha'])
            ->assertOk()
            ->assertResultPath('created', 'Alpha')
            ->assertResultPath('actor', 'actor:u1');

        self::assertCount(1, $recorder->calls);
        $context = $recorder->calls[0]['context'];
        self::assertInstanceOf(InvocationContext::class, $context);
        self::assertSame('actor:u1', $context->actor);
        self::assertTrue($context->verified);
        self::assertTrue($context->isAttributable());
        self::assertSame('cli', $context->channel);
        self::assertSame('items:create', $context->authorizationId);

        // Non-default surface flows into channel, and already-prefixed actor ids are normalized cleanly.
        $app->actingAsScopes('  actor: u9  ', ['items:write'])
            ->runOperation('items:create', ['name' => 'Beta'], surface: 'mcp')
            ->assertOk()
            ->assertResultPath('actor', 'actor:u9');

        self::assertCount(2, $recorder->calls);
        $second = $recorder->calls[1]['context'];
        self::assertInstanceOf(InvocationContext::class, $second);
        self::assertSame('actor:u9', $second->actor);
        self::assertSame('mcp', $second->channel);
        self::assertSame('items:create', $second->authorizationId);
    }

    public function testMultiScopeOperationUsesDisjunctiveAnyOfSemanticsAndWildcard(): void
    {
        [$app, $recorder] = $this->bootApp();

        // Any declared scope admits (parity with PolicyGate / RequireScopeMiddleware).
        $app->actingAsScopes('u1', ['agent:read'])
            ->runOperation('agent:inspect')
            ->assertOk()
            ->assertResultPath('actor', 'actor:u1');

        $app->actingAsScopes('u2', ['agent:answer'])
            ->runOperation('agent:inspect')
            ->assertOk()
            ->assertResultPath('actor', 'actor:u2');

        $app->actingAsScopes('admin', ['*'])
            ->runOperation('agent:inspect')
            ->assertOk()
            ->assertResultPath('actor', 'actor:admin');

        self::assertCount(3, $recorder->calls);

        // Holding none of the declared scopes refuses with scope_denied + scopes list (no bogus single scope).
        $refusal = $app->actingAsScopes('u3', ['other:read'])
            ->runOperation('agent:inspect')
            ->assertRefused('scope_denied')
            ->assertResultPath('scopes', ['agent:read', 'agent:answer'])
            ->assertResultPath('error', "One of scopes [agent:read, agent:answer] is required for operation 'agent:inspect'.");

        self::assertArrayNotHasKey('scope', $refusal->asArray());
        self::assertCount(3, $recorder->calls, 'Denied multi-scope call must never execute handler.');
    }

    public function testPermissionTypedOperationsFailClosedAndSupportCanAndFlatScopeFallback(): void
    {
        [$app, $recorder] = $this->bootApp();

        // 1. Unauthenticated caller on a permission-typed operation is refused with unauthenticated.
        $app->withAttribute('milpa.auth', null)
            ->runOperation('crm:publish')
            ->assertRefused('unauthenticated')
            ->assertResultPath('error', "Authentication is required for operation 'crm:publish'.");

        // 2. TestAuthContext / TestActor (no can() method) falls back to flat scope + wildcard.
        $app->actingAsScopes('u1', ['crm.items:read'])
            ->runOperation('crm:publish')
            ->assertRefused('permission_denied')
            ->assertResultPath('errorCode', 'permission_denied')
            ->assertResultPath('code', 'permission_denied')
            ->assertResultPath('permission', 'crm.items:publish')
            ->assertResultPath('error', "Permission 'crm.items:publish' is required for operation 'crm:publish'.");

        $app->actingAsScopes('u1', ['crm.items:publish'])
            ->runOperation('crm:publish')
            ->assertOk()
            ->assertResultPath('published', true)
            ->assertResultPath('actor', 'actor:u1');

        $app->actingAsScopes('admin', ['*'])
            ->runOperation('items:archive')
            ->assertOk()
            ->assertResultPath('archived', true);

        // 3. Auth context exposing public non-static can($resource, $action, $namespace) is authoritative.
        $canCalls = [];
        $canAllowingAuth = new class ($canCalls) {
            public object $actor;

            /** @param list<array{string, string, ?string}> $calls */
            public function __construct(
                /** @var list<array{string, string, ?string}> */
                private array &$calls,
            ) {
                $this->actor = (object) ['id' => 'perm-user'];
            }

            public function isAuthenticated(): bool
            {
                return true;
            }

            public function can(string $resource, string $action, ?string $namespace = null): bool
            {
                $this->calls[] = [$resource, $action, $namespace];

                return ($namespace === 'crm' && $resource === 'items' && $action === 'publish')
                    || ($namespace === null && $resource === 'items' && $action === 'archive');
            }
        };

        $app->actingAs($canAllowingAuth)
            ->runOperation('crm:publish')
            ->assertOk()
            ->assertResultPath('actor', 'actor:perm-user');

        $app->actingAs($canAllowingAuth)
            ->runOperation('items:archive')
            ->assertOk();

        self::assertSame([
            ['items', 'publish', 'crm'],
            ['items', 'archive', null],
        ], $canCalls);

        // When can() exists and denies, it must NOT fall back to hasScope() (fail closed!).
        $canDenyingButWildcardScope = new class () {
            public object $actor;

            public function __construct()
            {
                $this->actor = (object) ['id' => 'u-denied'];
            }

            public function isAuthenticated(): bool
            {
                return true;
            }

            public function can(string $resource, string $action, ?string $namespace = null): bool
            {
                return false;
            }

            public function hasScope(string $scope): bool
            {
                return true;
            }
        };

        $app->actingAs($canDenyingButWildcardScope)
            ->runOperation('crm:publish')
            ->assertRefused('permission_denied')
            ->assertResultPath('permission', 'crm.items:publish');

        // 4. Malformed declared permissions always fail closed with permission_denied even for wildcard actors.
        foreach (['items:bad_perm', 'items:bad_perm_colon', 'items:bad_perm_dot', 'items:bad_perm_empty_ns', 'items:bad_perm_space'] as $opName) {
            $app->actingAsScopes('admin', ['*'])
                ->runOperation($opName)
                ->assertRefused('permission_denied');
        }

        self::assertCount(4, $recorder->calls, 'Only the 4 authorized permission calls may run handlers.');
    }

    public function testUnauthenticatedContextRefusesScopedOperationWithoutRunningHandler(): void
    {
        [$app, $recorder] = $this->bootApp();

        $app->withAttribute('milpa.auth', null)
            ->runOperation('items:create', ['name' => 'NullAuth'])
            ->assertRefused('unauthenticated')
            ->assertResultPath('errorCode', 'unauthenticated')
            ->assertResultPath('code', 'unauthenticated')
            ->assertResultPath('error', "Authentication is required for operation 'items:create'.");

        $app->withAttribute('milpa.auth', 'scalar-token')
            ->runOperation('items:create', ['name' => 'ScalarAuth'])
            ->assertRefused('unauthenticated');

        $anonymous = new class () {
            public ?object $actor = null;

            public function isAuthenticated(): bool
            {
                return false;
            }
        };
        $app->actingAs($anonymous)
            ->runOperation('items:create', ['name' => 'AnonAuth'])
            ->assertRefused('unauthenticated');

        $truthyNonBoolAuth = new class () {
            public function isAuthenticated(): string
            {
                return 'yes';
            }
        };
        $app->withAttribute('milpa.auth', $truthyNonBoolAuth)
            ->runOperation('items:create', ['name' => 'TruthyAuth'])
            ->assertRefused('unauthenticated');

        $staticIsAuth = new class () {
            public static function isAuthenticated(): bool
            {
                return true;
            }
        };
        $app->withAttribute('milpa.auth', $staticIsAuth)
            ->runOperation('items:create', ['name' => 'StaticIsAuth'])
            ->assertRefused('unauthenticated');

        self::assertSame([], $recorder->calls, 'Unauthenticated calls must never execute scoped handlers.');
    }

    public function testPrivateMethodsPairedWithMagicCallAndThrowingCallbacksFailClosed(): void
    {
        [$app, $recorder] = $this->bootApp();

        // Private isAuthenticated() + private hasScope() + public __call() returning true must fail closed!
        $privateWithMagicAuth = new class () {
            /** @phpstan-ignore method.unused */
            private function isAuthenticated(): bool
            {
                return false;
            }

            /** @phpstan-ignore method.unused */
            private function hasScope(string $scope): bool
            {
                return false;
            }

            /** @param list<mixed> $args */
            public function __call(string $name, array $args): bool
            {
                return true;
            }
        };
        $app->withAttribute('milpa.auth', $privateWithMagicAuth)
            ->runOperation('items:create', ['name' => 'PrivateMagicIsAuth'])
            ->assertRefused('unauthenticated');

        // Public isAuthenticated(): true + private hasScope(): false + public __call(): true must fail closed!
        $publicAuthPrivateScopeWithMagic = new class () {
            public function isAuthenticated(): bool
            {
                return true;
            }

            /** @phpstan-ignore method.unused */
            private function hasScope(string $scope): bool
            {
                return false;
            }

            /** @phpstan-ignore method.unused */
            private function can(string $resource, string $action, ?string $namespace = null): bool
            {
                return false;
            }

            /** @param list<mixed> $args */
            public function __call(string $name, array $args): bool
            {
                return true;
            }
        };
        $app->withAttribute('milpa.auth', $publicAuthPrivateScopeWithMagic)
            ->runOperation('items:create', ['name' => 'PrivateMagicHasScope'])
            ->assertRefused('scope_denied');
        $app->withAttribute('milpa.auth', $publicAuthPrivateScopeWithMagic)
            ->runOperation('crm:publish')
            ->assertRefused('permission_denied');

        // Static hasScope() / static can() are rejected as non-instance methods.
        $staticMethodsAuth = new class () {
            public function isAuthenticated(): bool
            {
                return true;
            }

            public static function hasScope(string $scope): bool
            {
                return true;
            }

            public static function can(string $resource, string $action, ?string $namespace = null): bool
            {
                return true;
            }
        };
        $app->withAttribute('milpa.auth', $staticMethodsAuth)
            ->runOperation('items:create', ['name' => 'StaticScope'])
            ->assertRefused('scope_denied');
        $app->withAttribute('milpa.auth', $staticMethodsAuth)
            ->runOperation('crm:publish')
            ->assertRefused('permission_denied');

        // Throwing isAuthenticated(), hasScope(), and can() (or wrong arity) fail closed without uncaught exceptions.
        $throwingIsAuth = new class () {
            public function isAuthenticated(): bool
            {
                throw new \RuntimeException('broken auth backend');
            }
        };
        $app->withAttribute('milpa.auth', $throwingIsAuth)
            ->runOperation('items:create', ['name' => 'ThrowIsAuth'])
            ->assertRefused('unauthenticated');

        $wrongArityIsAuth = new class () {
            public function isAuthenticated(string $requiredArg): bool
            {
                return $requiredArg !== '';
            }
        };
        $app->withAttribute('milpa.auth', $wrongArityIsAuth)
            ->runOperation('items:create', ['name' => 'WrongArityIsAuth'])
            ->assertRefused('unauthenticated');

        $throwingScopeAndCan = new class () {
            public function isAuthenticated(): bool
            {
                return true;
            }

            public function hasScope(string $scope): bool
            {
                throw new \RuntimeException('scope lookup failed');
            }

            public function can(string $resource, string $action, ?string $namespace = null): bool
            {
                throw new \RuntimeException('permission lookup failed');
            }
        };
        $app->withAttribute('milpa.auth', $throwingScopeAndCan)
            ->runOperation('items:create', ['name' => 'ThrowScope'])
            ->assertRefused('scope_denied');
        $app->withAttribute('milpa.auth', $throwingScopeAndCan)
            ->runOperation('crm:publish')
            ->assertRefused('permission_denied');

        // Truthy non-bool hasScope() and missing hasScope() still fail closed.
        $missingHasScope = new class () {
            public function isAuthenticated(): bool
            {
                return true;
            }
        };
        $app->withAttribute('milpa.auth', $missingHasScope)
            ->runOperation('items:create', ['name' => 'NoHasScope'])
            ->assertRefused('scope_denied')
            ->assertResultPath('scope', 'items:write');

        $truthyNonBoolScope = new class () {
            public function isAuthenticated(): bool
            {
                return true;
            }

            public function hasScope(string $scope): string
            {
                return 'yes';
            }
        };
        $app->withAttribute('milpa.auth', $truthyNonBoolScope)
            ->runOperation('items:create', ['name' => 'TruthyScope'])
            ->assertRefused('scope_denied')
            ->assertResultPath('scope', 'items:write');

        // Duck-typed actor with non-list associative scopes array fails closed in TestAuthContext::hasScope().
        $associativeScopesActor = new class () {
            public string $id = 'assoc-1';

            /** @var array<string, string> */
            public array $scopes = ['key' => 'items:write'];
        };
        $app->actingAs($associativeScopesActor)
            ->runOperation('items:create', ['name' => 'AssocScopes'])
            ->assertRefused('scope_denied');

        self::assertSame([], $recorder->calls, 'Malformed or throwing auth objects must never execute handlers.');
    }

    public function testUnscopedOperationHonorsAttributionAndRejectsBlankOrBarePrefixIds(): void
    {
        [$app, $recorder] = $this->bootApp();

        // Unauthenticated milpa.auth on an unscoped operation runs without forging a verified actor.
        $app->withAttribute('milpa.auth', null)
            ->runOperation('items:public')
            ->assertOk()
            ->assertResultPath('actor', null);
        self::assertNull($recorder->calls[0]['context']);

        // Empty, whitespace-only, bare 'actor:', and 'actor:   ' IDs must NEVER forge verified actors.
        foreach (['', '   ', "\t\n", 'actor:', 'actor:   ', '  actor:  '] as $index => $bogusId) {
            $app->actingAsScopes($bogusId, [])
                ->runOperation('items:public')
                ->assertOk()
                ->assertResultPath('actor', null);
            self::assertNull($recorder->calls[$index + 1]['context'], \sprintf('Actor id "%s" must stay null.', $bogusId));
        }

        // Authenticated object with private actor property fails closed to null context without error.
        $privateActorAuth = new class () {
            /** @phpstan-ignore property.onlyWritten */
            private object $actor;

            public function __construct()
            {
                $this->actor = (object) ['id' => 'hidden'];
            }

            public function isAuthenticated(): bool
            {
                return true;
            }
        };
        $app->withAttribute('milpa.auth', $privateActorAuth)
            ->runOperation('items:public')
            ->assertOk()
            ->assertResultPath('actor', null);
        self::assertNull($recorder->calls[7]['context']);

        // Valid id (trimmed) supplies verified attribution.
        $app->actingAsScopes(' u2 ', [])
            ->runOperation('items:public')
            ->assertOk()
            ->assertResultPath('actor', 'actor:u2');
        $context = $recorder->calls[8]['context'];
        self::assertInstanceOf(InvocationContext::class, $context);
        self::assertSame('actor:u2', $context->actor);
        self::assertTrue($context->verified);
        self::assertSame('items:public', $context->authorizationId);
    }

    public function testUnscopedHarnessKeepsBackwardCompatibleDirectExecution(): void
    {
        [$app, $recorder] = $this->bootApp();

        // Without actingAs() / actingAsScopes() / withAttribute('milpa.auth', ...), runOperation skips auth checks.
        $app->runOperation('items:create', ['name' => 'Legacy'])
            ->assertOk()
            ->assertResultPath('created', 'Legacy')
            ->assertResultPath('actor', null);

        $app->runOperation('crm:publish')
            ->assertOk()
            ->assertResultPath('published', true);

        self::assertCount(2, $recorder->calls);
        self::assertNull($recorder->calls[0]['context']);
        self::assertNull($recorder->calls[1]['context']);
    }

    public function testExplicitContextIsPreservedWhenAuthorizedAndStillRefusedWhenDenied(): void
    {
        [$app, $recorder] = $this->bootApp();
        $custom = new InvocationContext(
            actor: 'actor:custom',
            verified: true,
            channel: 'web',
            executor: 'worker@test',
            authorizationId: 'decision-42',
            correlationId: 'corr-99',
        );

        $app->actingAsScopes('u1', ['items:write'])
            ->runOperation('items:create', ['name' => 'CustomCtx'], context: $custom)
            ->assertOk()
            ->assertResultPath('actor', 'actor:custom');

        self::assertCount(1, $recorder->calls);
        self::assertSame($custom, $recorder->calls[0]['context']);

        // Even with an explicit InvocationContext, missing scope still refuses fail-closed.
        $app->actingAsScopes('u1', ['items:read'])
            ->runOperation('items:create', ['name' => 'BlockedCustomCtx'], context: $custom)
            ->assertRefused('scope_denied')
            ->assertResultPath('scope', 'items:write');

        self::assertCount(1, $recorder->calls);
    }

    public function testActingAsDuckTypedActorEnforcesScopesAndPreservesBaseImmutability(): void
    {
        [$app, $recorder] = $this->bootApp();

        $duckActor = new readonly class ('svc-9', ['items:write']) {
            /** @param list<string> $scopes */
            public function __construct(
                public string $id,
                public array $scopes,
            ) {
            }
        };

        $scoped = $app->actingAs($duckActor);
        $scoped->runOperation('items:create', ['name' => 'Duck'])
            ->assertOk()
            ->assertResultPath('actor', 'actor:svc-9');

        $scoped->runOperation('agent:inspect')
            ->assertRefused('scope_denied')
            ->assertResultPath('scopes', ['agent:read', 'agent:answer']);

        // Base harness was not mutated by actingAs() or actingAsScopes().
        $restricted = $app->actingAsScopes('u1', ['items:read']);
        $restricted->runOperation('items:create', ['name' => 'Denied'])->assertRefused('scope_denied');

        $app->runOperation('items:create', ['name' => 'BaseUnmutated'])
            ->assertOk()
            ->assertResultPath('actor', null);

        self::assertCount(2, $recorder->calls);
        self::assertSame('actor:svc-9', $recorder->calls[0]['context']?->actor);
        self::assertNull($recorder->calls[1]['context']);
    }

    public function testCapabilityBriefingDocumentsRunOperationScopeAndPermissionEnforcement(): void
    {
        $manifest = json_decode((string) file_get_contents(\dirname(__DIR__) . '/composer.json'), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($manifest);
        $briefing = $manifest['extra']['milpa']['capability']['briefing'] ?? null;
        self::assertIsString($briefing);
        self::assertStringContainsString('actingAsScopes()', $briefing);
        self::assertStringContainsString('scope_denied', $briefing);
        self::assertStringContainsString('permission_denied', $briefing);
        self::assertStringContainsString('InvocationContext', $briefing);
    }
}
