<p align="center">
  <a href="https://github.com/getmilpa">
    <picture>
      <source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/getmilpa/core/main/art/lockup/milpa-lockup-v-color-dark.svg">
      <img src="https://raw.githubusercontent.com/getmilpa/core/main/art/lockup/milpa-lockup-v-color-light.svg" alt="Milpa" width="300">
    </picture>
  </a>
</p>

# Milpa Testing

> Isolated **contract-testing fixtures** and fluent **HTTP, Operation, and Event assertions** for Milpa apps — built directly on the real `Kernel`, `OperationRunner`, and PSR-15 `RequestHandler`. Works with PHPUnit out of the box, zero core coupling, zero cost when uninstalled, PHPStan Level 8 clean.

[![CI](https://github.com/getmilpa/testing/actions/workflows/ci.yml/badge.svg)](https://github.com/getmilpa/testing/actions/workflows/ci.yml)
[![Packagist](https://img.shields.io/packagist/v/milpa/testing.svg)](https://packagist.org/packages/milpa/testing)
[![PHP](https://img.shields.io/badge/php-%E2%89%A5%208.3-777bb4.svg)](https://www.php.net/)
[![License](https://img.shields.io/badge/license-Apache--2.0-blue.svg)](LICENSE)
[![Docs](https://img.shields.io/badge/docs-API%20reference-blue.svg)](https://getmilpa.github.io/testing/)

`milpa/testing` does **not** replace PHPUnit. It removes the repetitive container, PSR-7 request, middleware, event-dispatcher, and `OperationRunner` wiring that developers and governed agents otherwise rebuild in every plugin test suite. Each `TestApp::boot()` call boots an isolated `Kernel` with its own `DIContainer`, `TestEventRecorder`, and deterministic `FixedClock`, and every fluent assertion delegates natively to `PHPUnit\Framework\Assert` when PHPUnit is present.

## Install

```bash
composer require --dev milpa/testing
```

Because it declares `type: milpa-capability` and `extra.milpa.capability`, it also installs through Milpa's governed path:

```bash
php bin/coa capabilities:enable testing
```

## Quick example

```php
use Milpa\Testing\TestApp;

$app = TestApp::boot(
    plugins: [MyPlugin::class],
    config: ['storage' => ['driver' => 'memory']],
);

// 1. Assert declared operation metadata (effects & scopes):
$app->assertHasOperation('<domain>:<verb>')
    ->assertOperationMutates('<domain>:<verb>')
    ->assertOperationRequiresScopes('<domain>:<verb>', ['<domain>:write']);

// 2. Run operations through the real OperationRunner (and verify declared scopes with actingAsScopes):
$app->actingAsScopes('u1', ['<domain>:read'])
    ->runOperation('<domain>:<verb>', ['name' => 'Alpha'])
    ->assertRefused('scope_denied');

$app->actingAsScopes('u1', ['<domain>:write'])
    ->runOperation('<domain>:<verb>', ['name' => 'Alpha'])
    ->assertOk()
    ->assertResultPath('ok', true);

// 3. Test HTTP routes, cookies, JSON payloads, and permission refusals:
$app->get('/<path>')
    ->assertOk()
    ->assertNoCookies()
    ->assertJsonPath('ok', true);

$app->get('/<protected-path>')->assertUnauthorized();
$app->withBearer($token)->get('/<protected-path>')->assertOk();

// 4. Assert lifecycle and domain events recorded in this isolated boot:
$app->events()
    ->assertDispatched('kernel.booted', times: 1)
    ->assertDispatched('operation.executed');
```

## Forms, cookies and PSR-7 requests

```php
$client = $app->withCookie('session', $sessionId);
$client->postForm('/contacts', ['name' => 'Lee & Co', '_csrf' => $token])
    ->assertCreated();

$client->send($serverRequest)->assertOk();
```

`withCookie()` returns a scoped clone and supplies PSR-7 cookie parameters. `postForm()` sends an `application/x-www-form-urlencoded` body and exposes the original fields through `getParsedBody()`. Use `send()` for an existing PSR-7 server request, including uploaded files. The request passes through the same middleware and kernel as `get()` and `post()`. Explicit headers, cookie parameters and attributes take precedence over the client's defaults.

## Empty JSON objects

`post()`, `put()` and `patch()` encode an empty input array as `{}`. Nested lists keep their JSON array shape. `delete()` keeps its existing positional headers and attributes and sends no body by default. Pass `json: []` to send an empty object.

```php
$app->delete('/contacts/7', json: []);
$app->request('POST', '/batch', ['Content-Type' => 'application/json'], '[]');
```

## Configure services before boot

The optional `configureContainer` callback receives the app's own container after the clock and explicit services have been registered, before any plugins boot. For example, an app using `milpa/auth` can register its HTTP policy and plugin registry in one place.

```php
use Milpa\Auth\Http\AuthOperationHttpPolicy;
use Milpa\Command\OperationHttpPolicy;
use Milpa\Container\DIContainer;
use Milpa\Plugin\Contracts\PluginRegistryInterface;
use Milpa\Plugin\Registry\InMemoryPluginRegistry;
use Milpa\Testing\TestApp;
use Nyholm\Psr7\Factory\Psr17Factory;

$app = TestApp::boot(
    plugins: [OperationsHttpPlugin::class],
    configureContainer: static function (DIContainer $container): void {
        $factory = new Psr17Factory();
        $container->registerService(PluginRegistryInterface::class, new InMemoryPluginRegistry());
        $container->registerService(
            OperationHttpPolicy::class,
            new AuthOperationHttpPolicy($container, $factory, $factory),
        );
    },
);
```

For protected operations, wire your app's credential verifier or authentication context factory as well.

## API overview

| Type | Owns |
|---|---|
| `TestApp` | Isolated `Kernel::boot()` harness with pre-boot configuration (`services:`, `configureContainer:`), post-boot override (`withService()`), global PSR-15 `middleware:`, immutable request and auth scoping (`withBearer()`, `withHeader()`, `withAttribute()`, `withCookie()`, `actingAs()`, `actingAsScopes()`), HTTP helpers (`get`, `post`, `postForm`, `put`, `patch`, `delete`, `request`, `send`), `runOperation()` (enforcing declared ANY-of scopes or permissions fail-closed and supplying attributed `InvocationContext` when `milpa.auth` is set), and operation-contract assertions (`assertHasOperation`, `assertOperationReads`, `assertOperationMutates`, `assertOperationRequiresScopes`). |
| `TestResponse` | Immutable wrapper over PSR-7 `ResponseInterface` with `status()`, `body()`, `json()`, `header()`, and fluent assertions (`assertStatus`, `assertOk`, `assertCreated`, `assertNoContent`, `assertBadRequest`, `assertUnauthorized`, `assertForbidden`, `assertNotFound`, `assertMethodNotAllowed`, `assertHeader`, `assertHeaderMissing`, `assertNoCookies`, `assertJson`, `assertJsonPath`, `assertBodyContains`). |
| `OperationOutcome` | Typed outcome of `OperationRunner::run()` (`operation`, `result`, `exception`, `durationMs`) with `assertSucceeded`, `assertOk`, `assertRefused`, `assertThrown`, and `assertResultPath`. |
| `TestEventRecorder` | Decorating `MilpaEventDispatcherInterface` (preserving `DeclaredEvents` and `InterceptionSlot` semantics) with `all()`, `forEvent()`, `count()`, `reset()`, `assertDispatched()`, and `assertNotDispatched()`. |
| `RecordedEvent` | Immutable `(name, payload, async)` event record. |
| `ContractAssertionException` | Exception thrown on failed assertions when running outside PHPUnit. |

## Requirements

- PHP **≥ 8.3**
- Core Milpa runtime contracts (`milpa/core`, `milpa/command`, `milpa/console`, `milpa/events`, `milpa/http`, `milpa/runtime`) + `nyholm/psr7`
- Optional `phpunit/phpunit` (used automatically when present so assertions count natively in PHPUnit)

## Documentation

**Full API reference: [getmilpa.github.io/testing](https://getmilpa.github.io/testing/)** —
generated straight from the source DocBlocks and dressed with the Milpa design system.

Bundled agent skill: [`skills/testing/SKILL.md`](skills/testing/SKILL.md).

## Contributing

Contributions are welcome — see [CONTRIBUTING.md](CONTRIBUTING.md). Please report security
issues via [SECURITY.md](SECURITY.md), and note that this project follows a
[Code of Conduct](CODE_OF_CONDUCT.md).

## License

[Apache-2.0](LICENSE) © Rodrigo Vicente - TeamX Agency.

---

Milpa is designed, built, and maintained by **[Rodrigo Vicente - TeamX Agency](https://teamx.agency/?utm_source=github&utm_medium=readme&utm_campaign=milpa&utm_content=testing)**.
