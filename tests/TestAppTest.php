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

use Milpa\Interfaces\Event\EventDeclaration;
use Milpa\Support\FixedClock;
use Milpa\Testing\TestApp;
use Milpa\Testing\TestEventRecorder;
use Milpa\Testing\Tests\Fixtures\BearerGuardMiddleware;
use Milpa\Testing\Tests\Fixtures\SamplePlugin;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;

final class TestAppTest extends TestCase
{
    public function testHttpVerbsHeadersQueryAndJsonAssertions(): void
    {
        $clock = new FixedClock('2026-06-01T12:00:00+00:00');
        $app = TestApp::boot(
            plugins: [SamplePlugin::class],
            clock: $clock,
        );

        self::assertSame($clock, $app->clock());
        self::assertSame($app->kernel()->container(), $app->container());

        $scoped = $app->withHeader('X-Trace', 'trace-1')->withAttribute('milpa.actor', 'actor-7');

        // Base app remains unmutated by scoped helpers.
        $app->get('/ping')
            ->assertOk()
            ->assertNoCookies()
            ->assertHeader('X-Service', 'sample')
            ->assertHeaderMissing('X-Missing')
            ->assertJson(['ok' => true, 'actor' => null, 'trace' => ''])
            ->assertJsonPath('now', '2026-06-01T12:00:00+00:00');

        $response = $scoped->get('/ping?page=2&sort=asc');
        $response
            ->assertOk()
            ->assertJsonPath('actor', 'actor-7')
            ->assertJsonPath('trace', 'trace-1')
            ->assertJsonPath('query.page', '2')
            ->assertJsonPath('query.sort', 'asc');
        self::assertSame(200, $response->raw()->getStatusCode());

        $app->post('/echo', ['title' => 'alpha'])
            ->assertCreated()
            ->assertJsonPath('method', 'POST')
            ->assertJsonPath('payload.title', 'alpha')
            ->assertJsonPath('nested.items.0.label', 'first');

        $app->put('/echo', ['title' => 'beta'])
            ->assertCreated()
            ->assertJsonPath('method', 'PUT');

        $app->patch('/echo', ['title' => 'gamma'])
            ->assertCreated()
            ->assertJsonPath('method', 'PATCH');

        $app->delete('/echo')->assertNoContent();
        $app->get('/bad')->assertBadRequest()->assertJson(['ok' => false, 'code' => 'invalid_input']);
        $app->get('/plain')->assertOk()->assertBodyContains('plain world');
        $app->get('/missing')->assertNotFound();
        $app->post('/ping')->assertMethodNotAllowed();
    }

    public function testBearerAuthMiddlewareAndServiceOverride(): void
    {
        $app = TestApp::boot(
            plugins: [SamplePlugin::class],
            services: [
                BearerGuardMiddleware::class => new BearerGuardMiddleware('boot-token'),
            ],
        );

        $app->get('/private')->assertUnauthorized();
        $app->withBearer('wrong')->get('/private')->assertForbidden();
        $app->withBearer('boot-token')->get('/private')->assertOk()->assertJsonPath('secret', 'vault');

        // Replace guard post-boot via withService().
        $app->withService(BearerGuardMiddleware::class, new BearerGuardMiddleware('rotated-token'));
        $app->withBearer('boot-token')->get('/private')->assertForbidden();
        $app->withBearer('rotated-token')->get('/private')->assertOk();
    }

    public function testResponseJsonRejectsNonJsonAndScalarBodies(): void
    {
        $app = TestApp::boot(plugins: [SamplePlugin::class]);

        try {
            $app->get('/plain')->json();
            self::fail('Expected non-JSON response to fail.');
        } catch (AssertionFailedError $e) {
            self::assertStringContainsString('not valid JSON', $e->getMessage());
        }

        try {
            $app->get('/scalar')->json();
            self::fail('Expected scalar JSON response to fail.');
        } catch (AssertionFailedError $e) {
            self::assertStringContainsString('Expected JSON object or array', $e->getMessage());
        }
    }

    public function testOperationsContractInspectionExecutionAndOutcomes(): void
    {
        $app = TestApp::boot(
            plugins: [SamplePlugin::class],
            config: ['tag' => 'alpha'],
        );

        self::assertSame(['sample:boom', 'sample:mutate', 'sample:ping', 'sample:scalar'], $app->operationNames());
        $app
            ->assertHasOperation('sample:ping')
            ->assertOperationReads('sample:ping')
            ->assertOperationRequiresScopes('sample:ping', ['sample:read'])
            ->assertHasOperation('sample:mutate')
            ->assertOperationMutates('sample:mutate')
            ->assertOperationRequiresScopes('sample:mutate', ['sample:write']);

        $pingOutcome = $app->runOperation('sample:ping');
        self::assertTrue($pingOutcome->succeeded());
        self::assertFalse($pingOutcome->failed());
        self::assertGreaterThanOrEqual(0.0, $pingOutcome->durationMs);
        $pingOutcome->assertOk()->assertResultPath('data.tag', 'alpha');

        $app->runOperation('sample:mutate', [])->assertRefused('missing_name');
        $app->runOperation('sample:mutate', ['name' => 'record-1'])
            ->assertOk()
            ->assertResultPath('created', 'record-1');

        $boomOutcome = $app->runOperation('sample:boom');
        self::assertFalse($boomOutcome->succeeded());
        self::assertTrue($boomOutcome->failed());
        $boomOutcome->assertThrown(\RuntimeException::class);

        try {
            $app->runOperation('sample:scalar')->asArray();
            self::fail('Expected scalar operation return to fail asArray().');
        } catch (AssertionFailedError $e) {
            self::assertStringContainsString('to return array', $e->getMessage());
        }

        try {
            $app->operation('sample:nonexistent');
            self::fail('Expected missing operation lookup to fail.');
        } catch (AssertionFailedError $e) {
            self::assertStringContainsString('is not declared', $e->getMessage());
        }
    }

    public function testEventRecorderTracksDispatchesSubscribersAndDeclarations(): void
    {
        $app = TestApp::boot(plugins: [SamplePlugin::class]);
        $events = $app->events();

        self::assertNotEmpty($events->declared());
        self::assertNotEmpty($events->dispatched());
        $events->assertDispatched('kernel.booted', 1);

        $seen = [];
        $events->subscribe('sample.pinged', static function (string $eventName, array $payload) use (&$seen): void {
            $seen[] = [$eventName, $payload['tag'] ?? null];
        }, 10);
        self::assertTrue($events->hasSubscribers('sample.pinged'));
        self::assertCount(1, $events->getSubscribers('sample.pinged'));

        $events->declare(new EventDeclaration('sample.custom', SamplePlugin::class, 'Custom test event'));
        $events->reset();
        self::assertSame(0, $events->count());
        self::assertSame([], $events->all());
        $events->assertNotDispatched('sample.pinged');

        $app->runOperation('sample:ping')->assertOk();
        $events->assertDispatched('sample.pinged');
        $events->assertDispatched('sample.pinged', 1);
        $events->assertDispatched('operation.executing', 1);
        $events->assertDispatched('operation.executed', 1);
        self::assertSame([['sample.pinged', 'default']], $seen);
        self::assertGreaterThanOrEqual(3, $events->count());
        self::assertSame('sample.pinged', $events->forEvent('sample.pinged')[0]->name);
        self::assertSame(['tag' => 'default'], $events->forEvent('sample.pinged')[0]->payload);
        self::assertFalse($events->forEvent('sample.pinged')[0]->async);

        // Standalone recorder construction.
        $standalone = new TestEventRecorder();
        $standalone->dispatch('custom.ping', ['k' => 1], true);
        $standalone->assertDispatched('custom.ping', 1);
        self::assertTrue($standalone->forEvent('custom.ping')[0]->async);
    }

    public function testAssertRefusedMatchesErrorCodeAndNestedErrorCodeShapes(): void
    {
        $op = new \Milpa\Command\Operation(
            name: 'demo:refuse',
            description: 'Refuse',
            handler: static fn (array $in): array => $in,
            effects: \Milpa\Command\Effect\EffectProfile::readOnly(),
        );

        (new \Milpa\Testing\OperationOutcome($op, ['ok' => false, 'errorCode' => 'dup_key'], null, 0.1))
            ->assertRefused('dup_key');
        (new \Milpa\Testing\OperationOutcome($op, ['ok' => false, 'error' => ['code' => 'bad_state']], null, 0.1))
            ->assertRefused('bad_state');
    }

    public function testCapabilityBriefingDocumentsRunOperationAndAsArray(): void
    {
        $manifest = json_decode((string) file_get_contents(\dirname(__DIR__) . '/composer.json'), true, 512, \JSON_THROW_ON_ERROR);
        self::assertIsArray($manifest);
        $extra = $manifest['extra'] ?? null;
        self::assertIsArray($extra);
        $milpa = $extra['milpa'] ?? null;
        self::assertIsArray($milpa);
        $capability = $milpa['capability'] ?? null;
        self::assertIsArray($capability);
        $briefing = $capability['briefing'] ?? null;
        self::assertIsString($briefing);
        self::assertStringContainsString('runOperation(', $briefing);
        self::assertStringContainsString('->asArray()', $briefing);
        self::assertStringContainsString('->json()', $briefing);
    }
}
