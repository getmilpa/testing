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

use Milpa\Support\FixedClock;
use Milpa\Testing\TestApp;
use Milpa\Testing\Tests\Fixtures\SamplePlugin;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * F4.3 falsifier for milpa/testing: verifies complete isolation across booted harnesses and proves
 * that the exact same contract assertion fails on a broken app (unguarded private route) and passes
 * on the fixed app.
 */
final class FreshAppIsolationFalsifierTest extends TestCase
{
    public function testTwoBootedAppsShareZeroStateServicesEventsOrClock(): void
    {
        $appA = TestApp::boot(
            plugins: [SamplePlugin::class],
            config: ['tag' => 'app-a'],
            clock: new FixedClock('2026-01-01T00:00:00+00:00'),
        );
        $appB = TestApp::boot(
            plugins: [SamplePlugin::class],
            config: ['tag' => 'app-b'],
            clock: new FixedClock('2026-12-31T23:59:59+00:00'),
        );

        self::assertNotSame($appA->kernel(), $appB->kernel());
        self::assertNotSame($appA->container(), $appB->container());
        self::assertNotSame($appA->events(), $appB->events());

        $appA->events()->reset();
        $appB->events()->reset();

        $appA->runOperation('sample:ping')
            ->assertOk()
            ->assertResultPath('data.tag', 'app-a')
            ->assertResultPath('data.now', '2026-01-01T00:00:00+00:00');

        $appA->events()->assertDispatched('sample.pinged', 1);
        $appB->events()->assertNotDispatched('sample.pinged');

        $appB->runOperation('sample:ping')
            ->assertOk()
            ->assertResultPath('data.tag', 'app-b')
            ->assertResultPath('data.now', '2026-12-31T23:59:59+00:00');

        $appA->events()->assertDispatched('sample.pinged', 1);
        $appB->events()->assertDispatched('sample.pinged', 1);
    }

    public function testSameContractFailsOnBrokenAppAndPassesOnFixedApp(): void
    {
        $assertPrivateContract = static function (TestApp $app): void {
            $app->get('/private')->assertUnauthorized()->assertNoCookies();
            $app->withBearer('valid-token')->get('/private')->assertOk()->assertJsonPath('secret', 'vault');
        };

        $brokenApp = TestApp::boot(
            plugins: [SamplePlugin::class],
            config: ['broken_guard' => true],
        );

        $failedOnBroken = false;
        try {
            $assertPrivateContract($brokenApp);
        } catch (AssertionFailedError) {
            $failedOnBroken = true;
        }
        self::assertTrue($failedOnBroken, 'Contract must fail loud when auth guard is missing.');

        $fixedApp = TestApp::boot(
            plugins: [SamplePlugin::class],
            config: ['broken_guard' => false],
        );
        $assertPrivateContract($fixedApp);
    }

    public function testGlobalMiddlewarePipelineWrapsRequestHandler(): void
    {
        $markerMiddleware = new class () implements MiddlewareInterface {
            public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
            {
                return $handler->handle($request)->withHeader('X-Outer-Middleware', 'active');
            }
        };

        $app = TestApp::boot(
            plugins: [SamplePlugin::class],
            middleware: [$markerMiddleware],
        );

        $app->get('/ping')
            ->assertOk()
            ->assertHeader('X-Outer-Middleware', 'active')
            ->assertHeader('X-Service', 'sample');
    }
}
