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

        // Non-default surface flows into channel, and already-prefixed actor ids are not double-prefixed.
        $app->actingAsScopes('actor:u9', ['items:write'])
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

    public function testWildcardScopePassesMultiScopeOperation(): void
    {
        [$app, $recorder] = $this->bootApp();

        $app->actingAsScopes('admin', ['*'])
            ->runOperation('items:transfer', ['id' => 7])
            ->assertOk()
            ->assertResultPath('transferred', true);

        self::assertCount(1, $recorder->calls);
        $context = $recorder->calls[0]['context'];
        self::assertInstanceOf(InvocationContext::class, $context);
        self::assertSame('actor:admin', $context->actor);
        self::assertTrue($context->verified);
        self::assertSame('items:transfer', $context->authorizationId);
    }

    public function testMultiScopeOperationRefusesFirstMissingScopeInDeclarationOrder(): void
    {
        [$app, $recorder] = $this->bootApp();

        $app->actingAsScopes('u1', ['a:write'])
            ->runOperation('items:transfer', ['id' => 1])
            ->assertRefused('scope_denied')
            ->assertResultPath('scope', 'b:write')
            ->assertResultPath('error', "Scope 'b:write' is required for operation 'items:transfer'.");

        $app->actingAsScopes('u1', ['b:write'])
            ->runOperation('items:transfer', ['id' => 2])
            ->assertRefused('scope_denied')
            ->assertResultPath('scope', 'a:write')
            ->assertResultPath('error', "Scope 'a:write' is required for operation 'items:transfer'.");

        self::assertSame([], $recorder->calls, 'Partially scoped calls must never invoke the handler.');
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

        $privateIsAuth = new class () {
            /** @phpstan-ignore method.unused */
            private function isAuthenticated(): bool
            {
                return true;
            }
        };
        $app->withAttribute('milpa.auth', $privateIsAuth)
            ->runOperation('items:create', ['name' => 'PrivateIsAuth'])
            ->assertRefused('unauthenticated');

        self::assertSame([], $recorder->calls, 'Unauthenticated calls must never execute scoped handlers.');
    }

    public function testMalformedAuthObjectsFailClosedWithScopeDenied(): void
    {
        [$app, $recorder] = $this->bootApp();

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

        $privateHasScope = new class () {
            public function isAuthenticated(): bool
            {
                return true;
            }

            /** @phpstan-ignore method.unused */
            private function hasScope(string $scope): bool
            {
                return true;
            }
        };
        $app->withAttribute('milpa.auth', $privateHasScope)
            ->runOperation('items:create', ['name' => 'PrivateHasScope'])
            ->assertRefused('scope_denied')
            ->assertResultPath('scope', 'items:write');

        $magicHasScope = new class () {
            public function isAuthenticated(): bool
            {
                return true;
            }

            /** @param list<mixed> $args */
            public function __call(string $name, array $args): bool
            {
                return true;
            }
        };
        $app->withAttribute('milpa.auth', $magicHasScope)
            ->runOperation('items:create', ['name' => 'MagicHasScope'])
            ->assertRefused('scope_denied')
            ->assertResultPath('scope', 'items:write');

        self::assertSame([], $recorder->calls, 'Malformed auth objects must fail closed before handler execution.');
    }

    public function testUnscopedOperationHonorsAttributionWithoutForgingActors(): void
    {
        [$app, $recorder] = $this->bootApp();

        // Unauthenticated milpa.auth on an unscoped operation runs without forging a verified actor.
        $app->withAttribute('milpa.auth', null)
            ->runOperation('items:public')
            ->assertOk()
            ->assertResultPath('actor', null);
        self::assertNull($recorder->calls[0]['context']);

        // Authenticated actor with empty id never forges "actor:".
        $app->actingAsScopes('', [])
            ->runOperation('items:public')
            ->assertOk()
            ->assertResultPath('actor', null);
        self::assertNull($recorder->calls[1]['context']);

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
        self::assertNull($recorder->calls[2]['context']);

        // Authenticated actor with valid id supplies verified attribution.
        $app->actingAsScopes('u2', [])
            ->runOperation('items:public')
            ->assertOk()
            ->assertResultPath('actor', 'actor:u2');
        $context = $recorder->calls[3]['context'];
        self::assertInstanceOf(InvocationContext::class, $context);
        self::assertSame('actor:u2', $context->actor);
        self::assertTrue($context->verified);
        self::assertSame('items:public', $context->authorizationId);
    }

    public function testUnscopedHarnessKeepsBackwardCompatibleDirectExecution(): void
    {
        [$app, $recorder] = $this->bootApp();

        // Without actingAs() / actingAsScopes() / withAttribute('milpa.auth', ...), runOperation skips scope checks.
        $app->runOperation('items:create', ['name' => 'Legacy'])
            ->assertOk()
            ->assertResultPath('created', 'Legacy')
            ->assertResultPath('actor', null);

        self::assertCount(1, $recorder->calls);
        self::assertNull($recorder->calls[0]['context']);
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

        $scoped->runOperation('items:transfer', ['id' => 9])
            ->assertRefused('scope_denied')
            ->assertResultPath('scope', 'a:write');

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

    public function testCapabilityBriefingDocumentsRunOperationScopeEnforcement(): void
    {
        $manifest = json_decode((string) file_get_contents(\dirname(__DIR__) . '/composer.json'), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($manifest);
        $briefing = $manifest['extra']['milpa']['capability']['briefing'] ?? null;
        self::assertIsString($briefing);
        self::assertStringContainsString('actingAsScopes()', $briefing);
        self::assertStringContainsString('scope_denied', $briefing);
        self::assertStringContainsString('InvocationContext', $briefing);
    }
}
