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

use Milpa\Command\Effect\Mutation;
use Milpa\Command\InvocationContext;
use Milpa\Command\Operation;
use Milpa\Console\OperationRunner;
use Milpa\Container\DIContainer;
use Milpa\Interfaces\Clock;
use Milpa\Interfaces\Di\DIContainerInterface;
use Milpa\Runtime\Http\MiddlewarePipeline;
use Milpa\Runtime\Http\RequestHandler;
use Milpa\Runtime\Kernel;
use Milpa\Support\FixedClock;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;
use Psr\Http\Message\UriFactoryInterface;
use Psr\Http\Server\MiddlewareInterface;
use Throwable;

/**
 * Isolated per-test harness over the real Milpa {@see Kernel}, {@see OperationRunner},
 * PSR-15 {@see RequestHandler}, and {@see TestEventRecorder}.
 *
 * Every {@see self::boot()} constructs a fresh {@see DIContainer} and dispatcher so no state leaks
 * between tests. Request scoping helpers (`withBearer()`, `withHeader()`, `withCookie()`, `withAttribute()`) return
 * a cloned instance without mutating the base harness.
 */
final class TestApp
{
    private readonly OperationRunner $runner;

    /** @var array<string, Operation> */
    private readonly array $operations;

    /** @var array<string, array{string, string}> Original header spelling and value, keyed by lowercase name. */
    private array $defaultHeaders = [];

    /** @var array<string, string> */
    private array $defaultCookies = [];

    /** @var array<string, mixed> */
    private array $defaultAttributes = [];

    /**
     * @param list<MiddlewareInterface> $middleware
     */
    private function __construct(
        private readonly Kernel $kernel,
        private readonly DIContainer $container,
        private readonly TestEventRecorder $events,
        private readonly Clock $clock,
        private readonly array $middleware,
        private readonly Psr17Factory $psr17,
    ) {
        $this->runner = new OperationRunner($kernel->container(), $events);

        $byName = [];
        foreach ($kernel->commands() as $operation) {
            $byName[$operation->name] = $operation;
        }
        $this->operations = $byName;
    }

    /**
     * Boots a fresh, isolated Milpa {@see Kernel} wired with `$plugins`, `$config`, pre-registered
     * `$services`, optional global PSR-15 `$middleware`, and a deterministic {@see Clock}.
     * Before plugin boot, fill missing PSR-17 bindings for responses, streams, server requests, URIs and uploaded files.
     *
     * @param list<class-string>                 $plugins            plugin classes to boot in dependency order
     * @param array<string, mixed>               $config             app config bag exposed via `Milpa\Runtime\Config`
     * @param array<string, object>              $services           services pre-registered in the container before `Kernel::boot()`
     * @param list<MiddlewareInterface>          $middleware         optional outer PSR-15 middlewares wrapping `RequestHandler`
     * @param string|null                        $root               explicit host root path (defaults to sys_get_temp_dir())
     * @param Clock|null                         $clock              deterministic clock registered under `Milpa\Interfaces\Clock`
     * @param (callable(DIContainer): void)|null $configureContainer runs after clock and services registration and before kernel boot
     */
    public static function boot(
        array $plugins = [],
        array $config = [],
        array $services = [],
        array $middleware = [],
        ?string $root = null,
        ?Clock $clock = null,
        ?callable $configureContainer = null,
    ): self {
        $container = new DIContainer();
        $effectiveClock = $clock ?? new FixedClock('2026-01-01T00:00:00+00:00');
        $container->registerService(Clock::class, $effectiveClock);

        foreach ($services as $id => $service) {
            $container->registerService($id, $service);
        }

        if ($configureContainer !== null) {
            $configureContainer($container);
        }

        $psr17 = new Psr17Factory();
        foreach ([
            ResponseFactoryInterface::class,
            StreamFactoryInterface::class,
            ServerRequestFactoryInterface::class,
            UriFactoryInterface::class,
            UploadedFileFactoryInterface::class,
        ] as $interface) {
            if (!$container->has($interface)) {
                $container->registerService($interface, $psr17);
            }
        }

        $recorder = new TestEventRecorder();
        $kernel = Kernel::boot([
            'root' => $root ?? sys_get_temp_dir(),
            'plugins' => $plugins,
            'config' => $config,
            'container' => $container,
            'dispatcher' => $recorder,
        ]);

        return new self($kernel, $container, $recorder, $effectiveClock, $middleware, $psr17);
    }

    /**
     * Registers or explicitly replaces a service inside this test harness's container after boot.
     */
    public function withService(string $id, object $service): self
    {
        $this->container->replaceService($id, $service);

        return $this;
    }

    /**
     * Returns a scoped clone that attaches `$name: $value` to every subsequent HTTP request.
     */
    public function withHeader(string $name, string $value): self
    {
        $clone = clone $this;
        $clone->defaultHeaders[strtolower($name)] = [$name, $value];

        return $clone;
    }

    /**
     * Returns a scoped clone with a default PSR-7 cookie parameter.
     */
    public function withCookie(string $name, string $value): self
    {
        $clone = clone $this;
        $clone->defaultCookies[$name] = $value;

        return $clone;
    }

    /**
     * Returns a scoped clone that sends `Authorization: Bearer <token>` on every HTTP request.
     */
    public function withBearer(string $token): self
    {
        return $this->withHeader('Authorization', 'Bearer ' . $token);
    }

    /**
     * Returns a scoped clone that attaches PSR-7 request attribute `$name` on every HTTP request.
     */
    public function withAttribute(string $name, mixed $value): self
    {
        $clone = clone $this;
        $clone->defaultAttributes[$name] = $value;

        return $clone;
    }

    /**
     * Returns a scoped clone authenticated as `$actorOrContext` via the `milpa.auth` request attribute.
     *
     * Accepts a `Milpa\Auth\AuthContext`, a `Milpa\Auth\Actor`, or any duck-typed actor object
     * carrying an `id` property so apps can test authenticated routes with or without `milpa/auth`.
     */
    public function actingAs(object $actorOrContext): self
    {
        if (property_exists($actorOrContext, 'actor') && method_exists($actorOrContext, 'isAuthenticated')) {
            return $this->withAttribute('milpa.auth', $actorOrContext);
        }

        $wrapped = self::tryMilpaAuthContext($actorOrContext);

        return $this->withAttribute('milpa.auth', $wrapped ?? new TestAuthContext($actorOrContext));
    }

    /**
     * Returns a scoped clone authenticated as user `$id` holding `$scopes`, `$roles`, and `$claims`.
     *
     * Uses real `Milpa\Auth\AuthContext` + `Milpa\Auth\Actor` when `milpa/auth` is installed, and
     * falls back to {@see TestAuthContext} + {@see TestActor} otherwise.
     *
     * @param list<string>         $scopes
     * @param list<string>         $roles
     * @param array<string, mixed> $claims
     */
    public function actingAsScopes(
        string $id,
        array $scopes,
        array $roles = [],
        array $claims = [],
    ): self {
        $context = self::tryMilpaAuthScopes($id, $scopes, $roles, $claims)
            ?? new TestAuthContext(new TestActor($id, $scopes, $roles, $claims));

        return $this->withAttribute('milpa.auth', $context);
    }

    /**
     * Bridges an installed `Milpa\Auth\Actor` to `Milpa\Auth\AuthContext` without requiring `milpa/auth`.
     *
     * @codeCoverageIgnore
     */
    private static function tryMilpaAuthContext(object $actor): ?object
    {
        $authContextClass = 'Milpa\\Auth\\AuthContext';
        $actorClass = 'Milpa\\Auth\\Actor';
        if (!class_exists($authContextClass) || !class_exists($actorClass) || !$actor instanceof $actorClass) {
            return null;
        }
        /** @var callable(object): object $factory */
        $factory = [$authContextClass, 'authenticated'];

        return $factory($actor);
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
        $authContextClass = 'Milpa\\Auth\\AuthContext';
        $actorClass = 'Milpa\\Auth\\Actor';
        $actorTypeClass = 'Milpa\\Auth\\ActorType';
        if (!class_exists($authContextClass) || !class_exists($actorClass) || !enum_exists($actorTypeClass)) {
            return null;
        }
        $userCase = \constant($actorTypeClass . '::User');
        $actor = new $actorClass($id, $userCase, $scopes, $claims, $roles);
        /** @var callable(object): object $factory */
        $factory = [$authContextClass, 'authenticated'];

        return $factory($actor);
    }

    /**
     * Dispatches an HTTP request through the real PSR-15 {@see RequestHandler} (wrapped by any configured middleware).
     *
     * @param array<string, string> $headers
     * @param array<string, mixed>  $attributes
     */
    public function request(
        string $method,
        string $uri,
        array $headers = [],
        ?string $body = null,
        array $attributes = [],
    ): TestResponse {
        return $this->send($this->createRequest($method, $uri, $headers, $body, $attributes));
    }

    /**
     * @param array<string, string> $headers
     * @param array<string, mixed>  $attributes
     */
    private function createRequest(
        string $method,
        string $uri,
        array $headers,
        ?string $body,
        array $attributes,
    ): ServerRequestInterface {
        $request = $this->psr17->createServerRequest(strtoupper($method), $uri);
        // A PSR-17 factory derives Host from absolute URIs. Allow a scoped override before per-call headers.
        if (isset($this->defaultHeaders['host'])) {
            $request = $request->withHeader(...$this->defaultHeaders['host']);
        }

        $query = parse_url($uri, \PHP_URL_QUERY);
        if (\is_string($query) && $query !== '') {
            $parsedQuery = [];
            parse_str($query, $parsedQuery);
            $request = $request->withQueryParams($parsedQuery);
        }

        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        if ($body !== null) {
            $request = $request->withBody($this->psr17->createStream($body));
        }

        foreach ($attributes as $name => $value) {
            $request = $request->withAttribute($name, $value);
        }

        return $request;
    }

    /**
     * Dispatches a PSR-7 server request through the same middleware and kernel as the HTTP helpers.
     * Explicit headers, attributes (including null) and cookie parameters take priority over scoped defaults.
     */
    public function send(ServerRequestInterface $request): TestResponse
    {
        foreach ($this->defaultHeaders as [$name, $value]) {
            if (!$request->hasHeader($name)) {
                $request = $request->withHeader($name, $value);
            }
        }
        foreach (array_diff_key($this->defaultAttributes, $request->getAttributes()) as $name => $value) {
            $request = $request->withAttribute($name, $value);
        }
        if ($this->defaultCookies !== []) {
            $request = $request->withCookieParams(array_replace($this->defaultCookies, $request->getCookieParams()));
        }

        $tip = new RequestHandler($this->kernel, $this->psr17);
        $handler = $this->middleware === []
            ? $tip
            : new MiddlewarePipeline($this->middleware, $tip);

        return new TestResponse($handler->handle($request));
    }

    /**
     * Sends an HTTP GET request.
     *
     * @param array<string, string> $headers
     * @param array<string, mixed>  $attributes
     */
    public function get(string $uri, array $headers = [], array $attributes = []): TestResponse
    {
        return $this->request('GET', $uri, $headers, null, $attributes);
    }

    /**
     * Sends an HTTP POST request with a JSON-encoded body.
     *
     * @param array<string, mixed>  $json
     * @param array<string, string> $headers
     * @param array<string, mixed>  $attributes
     */
    public function post(string $uri, array $json = [], array $headers = [], array $attributes = []): TestResponse
    {
        return $this->jsonRequest('POST', $uri, $json, $headers, $attributes);
    }

    /**
     * Posts URL-encoded form fields as both the wire body and PSR-7 parsed body.
     *
     * @param array<string, mixed>  $fields
     * @param array<string, string> $headers
     * @param array<string, mixed>  $attributes
     */
    public function postForm(string $uri, array $fields, array $headers = [], array $attributes = []): TestResponse
    {
        $request = $this->createRequest(
            'POST',
            $uri,
            array_merge(['Content-Type' => 'application/x-www-form-urlencoded'], $headers),
            http_build_query($fields, '', '&'),
            $attributes,
        );

        return $this->send($request->withParsedBody($fields));
    }

    /**
     * Sends an HTTP PUT request with a JSON-encoded body.
     *
     * @param array<string, mixed>  $json
     * @param array<string, string> $headers
     * @param array<string, mixed>  $attributes
     */
    public function put(string $uri, array $json = [], array $headers = [], array $attributes = []): TestResponse
    {
        return $this->jsonRequest('PUT', $uri, $json, $headers, $attributes);
    }

    /**
     * Sends an HTTP PATCH request with a JSON-encoded body.
     *
     * @param array<string, mixed>  $json
     * @param array<string, string> $headers
     * @param array<string, mixed>  $attributes
     */
    public function patch(string $uri, array $json = [], array $headers = [], array $attributes = []): TestResponse
    {
        return $this->jsonRequest('PATCH', $uri, $json, $headers, $attributes);
    }

    /**
     * Sends an HTTP DELETE request. Pass json: [] for an empty object or omit it to send no body.
     *
     * @param array<string, string>     $headers
     * @param array<string, mixed>      $attributes
     * @param array<string, mixed>|null $json
     */
    public function delete(string $uri, array $headers = [], array $attributes = [], ?array $json = null): TestResponse
    {
        return $json === null
            ? $this->request('DELETE', $uri, $headers, null, $attributes)
            : $this->jsonRequest('DELETE', $uri, $json, $headers, $attributes);
    }

    /**
     * Executes a declared {@see Operation} by name through the real {@see OperationRunner}.
     *
     * @param array<string, mixed> $input
     */
    public function runOperation(
        string $name,
        array $input = [],
        string $surface = 'cli',
        ?InvocationContext $context = null,
    ): OperationOutcome {
        $operation = $this->operation($name);
        $started = hrtime(true);

        try {
            $result = $this->runner->run($operation, $input, $surface, $context);
            $elapsedMs = (hrtime(true) - $started) / 1_000_000.0;

            return new OperationOutcome($operation, $result, null, $elapsedMs);
        } catch (Throwable $e) {
            $elapsedMs = (hrtime(true) - $started) / 1_000_000.0;

            return new OperationOutcome($operation, null, $e, $elapsedMs);
        }
    }

    /**
     * Whether a booted plugin declared an operation named `$name`.
     */
    public function hasOperation(string $name): bool
    {
        return \array_key_exists($name, $this->operations);
    }

    /**
     * Returns all declared operation names sorted alphabetically.
     *
     * @return list<string>
     */
    public function operationNames(): array
    {
        $names = array_keys($this->operations);
        sort($names);

        return $names;
    }

    /**
     * Returns the declared {@see Operation} for `$name`, failing the assertion if absent.
     */
    public function operation(string $name): Operation
    {
        if (!\array_key_exists($name, $this->operations)) {
            AssertsContracts::fail(\sprintf(
                'Operation "%s" is not declared. Declared operations: [%s].',
                $name,
                implode(', ', $this->operationNames()),
            ));
        }

        return $this->operations[$name];
    }

    /**
     * Asserts that operation `$name` is declared by a booted plugin.
     */
    public function assertHasOperation(string $name): self
    {
        AssertsContracts::isTrue(
            $this->hasOperation($name),
            \sprintf('Expected operation "%s" to be declared. Declared: [%s].', $name, implode(', ', $this->operationNames())),
        );

        return $this;
    }

    /**
     * Asserts that operation `$name` is declared read-only (`mutating === false` and `Mutation::None` when profiled).
     */
    public function assertOperationReads(string $name): self
    {
        $op = $this->operation($name);
        AssertsContracts::isFalse(
            $op->mutating,
            \sprintf('Expected operation "%s" to be read-only (mutating=false).', $name),
        );
        if ($op->effects !== null) {
            AssertsContracts::same(
                Mutation::None,
                $op->effects->mutation,
                \sprintf('Expected operation "%s" effect mutation to be Mutation::None.', $name),
            );
        }

        return $this;
    }

    /**
     * Asserts that operation `$name` declares mutation (`mutating === true`).
     */
    public function assertOperationMutates(string $name): self
    {
        $op = $this->operation($name);
        AssertsContracts::isTrue(
            $op->mutating,
            \sprintf('Expected operation "%s" to declare mutation (mutating=true).', $name),
        );

        return $this;
    }

    /**
     * Asserts that operation `$name` declares the exact required `$expectedScopes`.
     *
     * @param list<string> $expectedScopes
     */
    public function assertOperationRequiresScopes(string $name, array $expectedScopes): self
    {
        $op = $this->operation($name);
        AssertsContracts::same(
            $expectedScopes,
            $op->scopes,
            \sprintf('Scope mismatch on operation "%s".', $name),
        );

        return $this;
    }

    /**
     * Underlying booted {@see Kernel}.
     */
    public function kernel(): Kernel
    {
        return $this->kernel;
    }

    /**
     * Isolated DI container of this harness.
     */
    public function container(): DIContainerInterface
    {
        return $this->kernel->container();
    }

    /**
     * Decorating event recorder capturing every event dispatched during boot and tests.
     */
    public function events(): TestEventRecorder
    {
        return $this->events;
    }

    /**
     * Deterministic {@see Clock} registered in this harness.
     */
    public function clock(): Clock
    {
        return $this->clock;
    }

    /**
     * @param array<string, mixed>  $json
     * @param array<string, string> $headers
     * @param array<string, mixed>  $attributes
     */
    private function jsonRequest(
        string $method,
        string $uri,
        array $json,
        array $headers,
        array $attributes,
    ): TestResponse {
        $mergedHeaders = array_merge(['Content-Type' => 'application/json'], $headers);
        $encoded = $json === [] ? '{}' : json_encode($json, \JSON_THROW_ON_ERROR);

        return $this->request($method, $uri, $mergedHeaders, $encoded, $attributes);
    }
}
