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

use Milpa\Testing\TestActor;
use Milpa\Testing\TestApp;
use Milpa\Testing\TestAuthContext;
use Milpa\Testing\TestResponse;
use Milpa\Testing\Tests\Fixtures\SamplePlugin;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class LaravelParityAssertionsTest extends TestCase
{
    public function testActingAsAndActingAsScopesAttachMilpaAuthWithoutMutatingBaseApp(): void
    {
        $inspector = new class () implements MiddlewareInterface {
            /** @var list<?object> */
            public array $seen = [];

            public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
            {
                $auth = $request->getAttribute('milpa.auth');
                $this->seen[] = \is_object($auth) ? $auth : null;

                return $handler->handle($request);
            }
        };

        $app = TestApp::boot(
            plugins: [SamplePlugin::class],
            middleware: [$inspector],
        );

        $app->get('/ping')->assertOk();
        self::assertNull($inspector->seen[0], 'base harness stays unauthenticated');

        $scoped = $app->actingAsScopes('user-42', ['posts:read', 'posts:write'], roles: ['editor'], claims: ['tenant' => 't1']);
        $scoped->get('/ping')->assertOk();
        $scopedAuth = $inspector->seen[1];
        if (class_exists(\Milpa\Auth\AuthContext::class) && class_exists(\Milpa\Auth\Actor::class) && enum_exists(\Milpa\Auth\ActorType::class)) {
            self::assertInstanceOf(\Milpa\Auth\AuthContext::class, $scopedAuth);
            self::assertTrue($scopedAuth->isAuthenticated());
            self::assertInstanceOf(\Milpa\Auth\Actor::class, $scopedAuth->actor);
            self::assertSame('user-42', $scopedAuth->actor->id);
            self::assertSame(['posts:read', 'posts:write'], $scopedAuth->actor->scopes);
            self::assertSame(['editor'], $scopedAuth->actor->roles);
            self::assertSame(['tenant' => 't1'], $scopedAuth->actor->claims);
        } else {
            self::assertInstanceOf(TestAuthContext::class, $scopedAuth);
            self::assertTrue($scopedAuth->isAuthenticated());
            self::assertInstanceOf(TestActor::class, $scopedAuth->actor);
            self::assertSame('user-42', $scopedAuth->actor->id);
            self::assertTrue($scopedAuth->hasScope('posts:read'));
            self::assertTrue($scopedAuth->hasAnyScope(['admin', 'posts:write']));
            self::assertFalse($scopedAuth->hasAnyScope(['admin', 'billing:write']));
            self::assertTrue($scopedAuth->actor->hasAnyScope(['posts:read']));
            self::assertFalse($scopedAuth->actor->hasAnyScope(['nope']));
            self::assertTrue($scopedAuth->actor->hasRole('editor'));
            self::assertFalse($scopedAuth->actor->hasRole('owner'));
        }

        // Base harness remains untouched after scoped clone usage.
        $app->get('/ping')->assertOk();
        self::assertNull($inspector->seen[2]);

        // actingAs() accepts a duck-typed actor object with scopes or an already-wrapped context.
        $duckActor = new readonly class ('svc-9', ['*']) {
            /** @param list<string> $scopes */
            public function __construct(
                public string $id,
                public array $scopes,
            ) {
            }
        };
        $app->actingAs($duckActor)->get('/ping')->assertOk();
        $duckAuth = $inspector->seen[3];
        self::assertInstanceOf(TestAuthContext::class, $duckAuth);
        self::assertTrue($duckAuth->isAuthenticated());
        self::assertTrue($duckAuth->hasScope('anything:at-all'));
        self::assertTrue($duckAuth->hasAnyScope(['anything']));

        $app->actingAs($duckAuth)->get('/ping')->assertOk();
        self::assertSame($duckAuth, $inspector->seen[4]);
    }

    public function testStatusAndValidationErrorAssertionsCoverMilpaAndLaravelShapes(): void
    {
        $conflict = new TestResponse(new Response(409, ['Content-Type' => 'application/json'], '{"ok":false,"code":"duplicate"}'));
        $conflict->assertConflict()->assertJson(['ok' => false]);

        $throttled = new TestResponse(new Response(429, ['Content-Type' => 'application/json'], '{"error":"rate_limited"}'));
        $throttled->assertTooManyRequests();

        $milpa422 = new TestResponse(new Response(
            422,
            ['Content-Type' => 'application/json'],
            '{"errors":["missing required field \'email\'","field \'age\': value too small (min: 18)"]}',
        ));
        $milpa422->assertUnprocessable()->assertJsonValidationErrors(['email', 'age']);

        $laravel422 = new TestResponse(new Response(
            422,
            ['Content-Type' => 'application/json'],
            '{"errors":{"email":["must be valid"],"slug":["already taken"]}}',
        ));
        $laravel422->assertUnprocessable()->assertJsonValidationErrors(['email', 'slug']);

        try {
            $milpa422->assertJsonValidationErrors(['nonexistent_field']);
            self::fail('Expected missing validation error field to fail.');
        } catch (AssertionFailedError $e) {
            self::assertStringContainsString('nonexistent_field', $e->getMessage());
        }
    }

    public function testJsonCountAndJsonStructureAssertionsPassAndFailCleanly(): void
    {
        $response = new TestResponse(new Response(
            200,
            ['Content-Type' => 'application/json'],
            (string) json_encode([
                'ok' => true,
                'meta' => ['page' => 1, 'total' => 2],
                'items' => [
                    ['id' => 1, 'title' => 'Alpha'],
                    ['id' => 2, 'title' => 'Beta'],
                ],
            ]),
        ));

        $response
            ->assertJsonCount(3)
            ->assertJsonCount(2, 'items')
            ->assertJsonStructure([
                'ok',
                'meta' => ['page', 'total'],
                'items' => ['*' => ['id', 'title']],
            ]);

        try {
            $response->assertJsonCount(5, 'items');
            self::fail('Expected wrong count to fail.');
        } catch (AssertionFailedError $e) {
            self::assertStringContainsString('to have 5 item(s), got 2', $e->getMessage());
        }

        try {
            $response->assertJsonStructure(['items' => ['*' => ['id', 'missing_col']]]);
            self::fail('Expected missing wildcard key to fail.');
        } catch (AssertionFailedError $e) {
            self::assertStringContainsString('items.0.missing_col', $e->getMessage());
        }

        try {
            $response->assertJsonStructure(['meta' => ['*' => ['page']]]);
            self::fail('Expected non-list wildcard check to fail.');
        } catch (AssertionFailedError $e) {
            self::assertStringContainsString('Expected JSON list at "meta"', $e->getMessage());
        }

        try {
            $response->assertJsonCount(1, 'missing.path');
            self::fail('Expected missing dotPath to fail assertJsonCount.');
        } catch (AssertionFailedError $e) {
            self::assertStringContainsString('missing.path', $e->getMessage());
        }

        try {
            $response->assertJsonCount(1, 'ok');
            self::fail('Expected non-array dotPath to fail assertJsonCount.');
        } catch (AssertionFailedError $e) {
            self::assertStringContainsString('to be an array', $e->getMessage());
        }

        try {
            $response->assertJsonStructure(['ok' => ['nested']]);
            self::fail('Expected scalar nested object check to fail.');
        } catch (AssertionFailedError $e) {
            self::assertStringContainsString('to be an object/array', $e->getMessage());
        }

        $scalarList = new TestResponse(new Response(200, ['Content-Type' => 'application/json'], '{"tags":["a","b"]}'));
        try {
            $scalarList->assertJsonStructure(['tags' => ['*' => ['id']]]);
            self::fail('Expected scalar list item under wildcard to fail.');
        } catch (AssertionFailedError $e) {
            self::assertStringContainsString('Expected object/array at "tags.0"', $e->getMessage());
        }

        try {
            $scalarList->assertJsonValidationErrors(['tags']);
            self::fail('Expected response without errors array to fail.');
        } catch (AssertionFailedError $e) {
            self::assertStringContainsString('contain an "errors" array', $e->getMessage());
        }
    }
}
