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

use Milpa\Container\DIContainer;
use Milpa\Interfaces\Clock;
use Milpa\Interfaces\Event\MilpaEventDispatcherInterface;
use Milpa\Support\FixedClock;
use Milpa\Testing\TestApp;
use Milpa\Testing\Tests\Fixtures\BearerGuardMiddleware;
use Milpa\Testing\Tests\Fixtures\RequestCapture;
use Milpa\Testing\Tests\Fixtures\SamplePlugin;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;
use Psr\Http\Message\UriFactoryInterface;

final class HttpRequestsTest extends TestCase
{
    public function testOneFactoryPerAppIsAvailableAtPluginBootAndInTheController(): void
    {
        $container = TestApp::boot()->container();
        $factory = $container->get(ResponseFactoryInterface::class);
        self::assertInstanceOf(Psr17Factory::class, $factory);
        self::assertSame($factory, $container->get(StreamFactoryInterface::class));
        self::assertSame($factory, $container->get(ServerRequestFactoryInterface::class));
        self::assertSame($factory, $container->get(UriFactoryInterface::class));
        self::assertSame($factory, $container->get(UploadedFileFactoryInterface::class));

        $app = TestApp::boot(plugins: [SamplePlugin::class]);
        self::assertNotSame($factory, $app->container()->get(ResponseFactoryInterface::class));
        $app->post('/echo', ['name' => 'sample'])
            ->assertCreated()
            ->assertJsonPath('payload.name', 'sample');
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function testCallerResponseFactoryTakesPrecedenceOverTheDefault(bool $viaServices): void
    {
        $custom = $this->createStub(ResponseFactoryInterface::class);
        $custom->method('createResponse')->willReturn(new Response(201, ['X-Factory' => 'caller']));
        $app = TestApp::boot(
            plugins: [SamplePlugin::class],
            services: $viaServices ? [ResponseFactoryInterface::class => $custom] : [],
            configureContainer: static function (DIContainer $container) use ($viaServices, $custom): void {
                if (!$viaServices) {
                    $container->registerService(ResponseFactoryInterface::class, $custom);
                }
            },
        );

        $container = $app->container();
        self::assertSame($custom, $container->get(ResponseFactoryInterface::class));
        $factory = $container->get(StreamFactoryInterface::class);
        self::assertInstanceOf(Psr17Factory::class, $factory);
        self::assertSame($factory, $container->get(ServerRequestFactoryInterface::class));
        self::assertSame($factory, $container->get(UriFactoryInterface::class));
        self::assertSame($factory, $container->get(UploadedFileFactoryInterface::class));
        $app->post('/echo')->assertHeader('X-Factory', 'caller')->assertJsonPath('method', 'POST');
    }

    public function testEmptyJsonPayloadsUseAnObjectAndKeepNestedArrays(): void
    {
        $capture = new RequestCapture();
        $app = TestApp::boot(middleware: [$capture]);
        foreach (['post', 'put', 'patch'] as $method) {
            $app->{$method}('/input', [])->assertNoContent();
            self::assertSame(strtoupper($method), $capture->request->getMethod());
            self::assertSame('application/json', $capture->request->getHeaderLine('content-type'));
            self::assertSame('{}', (string) $capture->request->getBody());
        }

        $app->patch('/input', ['ids' => [], 'list' => [1, 2]]);
        self::assertSame('{"ids":[],"list":[1,2]}', (string) $capture->request->getBody());
        $app->request('POST', '/input', ['Content-Type' => 'application/json'], '[]');
        self::assertSame('[]', (string) $capture->request->getBody());
    }

    public function testDeletePreservesPositionalHeadersAndAttributesAndAcceptsAnOptionalJsonObject(): void
    {
        $capture = new RequestCapture();
        $app = TestApp::boot(middleware: [$capture]);
        $app->delete('/input', ['X-Trace' => 'legacy'], ['actor' => 'caller'])->assertNoContent();
        self::assertSame('DELETE', $capture->request->getMethod());
        self::assertSame('legacy', $capture->request->getHeaderLine('X-Trace'));
        self::assertSame('caller', $capture->request->getAttribute('actor'));
        self::assertFalse($capture->request->hasHeader('Content-Type'));
        self::assertSame('', (string) $capture->request->getBody());

        $app->delete('/input', json: [])->assertNoContent();
        self::assertSame('DELETE', $capture->request->getMethod());
        self::assertSame('application/json', $capture->request->getHeaderLine('Content-Type'));
        self::assertSame('{}', (string) $capture->request->getBody());
        $app->delete('/input', json: ['reason' => 'expired']);
        self::assertSame('{"reason":"expired"}', (string) $capture->request->getBody());
    }

    public function testFormRequestsIncludeCookiesParsedFieldsAndTheEncodedBody(): void
    {
        $capture = new RequestCapture();
        $app = TestApp::boot(middleware: [$capture]);
        $scoped = $app->withCookie('session', 'first')->withCookie('other', 'kept')
            ->withHeader('X-Trace', 'initial')->withAttribute('consumer', 'initial');
        $fields = ['_csrf' => 'a+b', 'name' => 'Lee & Co', 'ids' => ['01', '02']];
        $scoped->withCookie('session', 'second')->postForm(
            '/input?page=2',
            $fields,
            ['X-Trace' => 'submit'],
            ['consumer' => 'intake'],
        )->assertNoContent();

        $request = $capture->request;
        self::assertSame('POST', $request->getMethod());
        self::assertSame(['page' => '2'], $request->getQueryParams());
        self::assertSame('application/x-www-form-urlencoded', $request->getHeaderLine('Content-Type'));
        self::assertSame($fields, $request->getParsedBody());
        self::assertSame('_csrf=a%2Bb&name=Lee+%26+Co&ids%5B0%5D=01&ids%5B1%5D=02', (string) $request->getBody());
        self::assertSame(['session' => 'second', 'other' => 'kept'], $request->getCookieParams());
        self::assertSame('submit', $request->getHeaderLine('X-Trace'));
        self::assertSame('intake', $request->getAttribute('consumer'));

        $scoped->get('/input');
        self::assertSame(['session' => 'first', 'other' => 'kept'], $capture->request->getCookieParams());
        self::assertSame('initial', $capture->request->getAttribute('consumer'));
        $app->postForm('/input', []);
        self::assertSame([], $capture->request->getCookieParams());
        self::assertSame([], $capture->request->getParsedBody());
        self::assertSame('', (string) $capture->request->getBody());
    }

    public function testSendPreservesTheRequestAndRunsTheRouteMiddleware(): void
    {
        $capture = new RequestCapture();
        $request = (new ServerRequest('POST', '/input?original=1', ['X-Trace' => 'abc'], 'original'))
            ->withParsedBody(['name' => 'Lee'])
            ->withQueryParams(['application' => '2'])
            ->withCookieParams(['session' => 'value'])
            ->withAttribute('actor', 'user');

        TestApp::boot(middleware: [$capture])->send($request)->assertNoContent();
        self::assertSame($request, $capture->request);

        $app = TestApp::boot(plugins: [SamplePlugin::class]);
        $private = new ServerRequest('GET', '/private');
        $app->send($private)->assertUnauthorized();
        $app->withBearer('valid-token')->send($private)->assertOk();
        $app->send($private->withHeader('Authorization', 'Bearer valid-token'))->assertOk();
        $app->send($private)->assertUnauthorized();
    }

    public function testHeaderNamesAreCaseInsensitiveAndAnExplicitHostWins(): void
    {
        $capture = new RequestCapture();
        $client = TestApp::boot(middleware: [$capture])
            ->withHeader('Host', 'tenant.example')
            ->withHeader('X-Trace', 'first')
            ->withHeader('x-trace', 'second')
            ->withHeader('X-Trace', 'last');

        $client->get('https://origin.example/input');
        self::assertSame('tenant.example', $capture->request->getHeaderLine('Host'));
        self::assertSame(['last'], $capture->request->getHeader('x-trace'));
        $client->get('https://origin.example/input', ['host' => 'explicit.example']);
        self::assertSame('explicit.example', $capture->request->getHeaderLine('Host'));
        $client->send(new ServerRequest('GET', 'https://request.example/input'));
        self::assertSame('request.example', $capture->request->getHeaderLine('Host'));
    }

    public function testSendFillsMissingDefaultsWithoutOverwritingExplicitRequestValues(): void
    {
        $capture = new RequestCapture();
        $base = TestApp::boot(middleware: [$capture]);
        $client = $base->withCookie('session', 'default')->withCookie('theme', 'light')
            ->withHeader('X-Trace', 'default')->withHeader('X-Source', 'client')
            ->withAttribute('actor', 'default')->withAttribute('tenant', 'client');
        $original = (new ServerRequest('POST', '/input?wire=1', ['x-trace' => ['one', 'two']], 'raw'))
            ->withQueryParams(['parsed' => '2'])
            ->withCookieParams(['session' => 'explicit'])
            ->withParsedBody(['name' => 'Lee'])
            ->withAttribute('actor', null);
        $client->send($original)->assertNoContent();

        $sent = $capture->request;
        self::assertSame(['one', 'two'], $sent->getHeader('X-Trace'));
        self::assertSame('client', $sent->getHeaderLine('X-Source'));
        self::assertSame(['session' => 'explicit', 'theme' => 'light'], $sent->getCookieParams());
        self::assertArrayHasKey('actor', $sent->getAttributes());
        self::assertNull($sent->getAttribute('actor'));
        self::assertSame('client', $sent->getAttribute('tenant'));
        self::assertSame(['parsed' => '2'], $sent->getQueryParams());
        self::assertSame(['name' => 'Lee'], $sent->getParsedBody());
        self::assertSame($original->getBody(), $sent->getBody());
        self::assertSame('raw', (string) $sent->getBody());
        self::assertSame(['session' => 'explicit'], $original->getCookieParams());
        self::assertFalse($original->hasHeader('X-Source'));
        self::assertNull($original->getAttribute('tenant'));

        $base->send($original);
        self::assertSame($original, $capture->request);
    }

    public function testTheContainerCallbackSeesServicesAndRunsBeforePluginBoot(): void
    {
        $clock = new FixedClock('2030-03-01T00:00:00Z');
        $marker = new \stdClass();
        $app = TestApp::boot(
            plugins: [SamplePlugin::class],
            services: ['host.marker' => $marker],
            clock: $clock,
            configureContainer: static function (DIContainer $container) use ($clock, $marker): void {
                self::assertSame($clock, $container->get(Clock::class));
                self::assertSame($marker, $container->get('host.marker'));
                self::assertFalse($container->has(MilpaEventDispatcherInterface::class));
                $container->registerService('host.parent', $container);
                $container->registerService(BearerGuardMiddleware::class, new BearerGuardMiddleware('pre-boot'));
            },
        );
        self::assertSame($app->container(), $app->container()->get('host.parent'));
        $app->withBearer('pre-boot')->get('/private')->assertOk();
        $other = TestApp::boot(plugins: [SamplePlugin::class]);
        self::assertFalse($other->container()->has('host.parent'));
        $other->withBearer('pre-boot')->get('/private')->assertForbidden();
    }
}
