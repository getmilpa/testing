---
name: milpa-testing
description: Use milpa/testing for isolated PHPUnit contract fixtures over real Milpa Kernel, OperationRunner, RequestHandler, PSR-15 middleware, and event recording.
---

# Using `milpa/testing`

Boot an isolated harness per test over the real Milpa `Kernel`, `OperationRunner`, and PSR-15 `RequestHandler` without duplicating container, request, or event wiring across tests.

## 1. Boot an isolated test harness

```php
use Milpa\Testing\TestApp;

$app = TestApp::boot(
    plugins: [MyPlugin::class],
    config: ['storage' => ['driver' => 'memory']],
);
```

## 2. Test HTTP routes and permission refusals

```php
$app->get('/<path>')
    ->assertOk()
    ->assertNoCookies()
    ->assertJsonPath('ok', true);

$app->get('/<protected-path>')
    ->assertUnauthorized();

$app->withBearer($validToken)
    ->post('/<resource>', ['name' => 'Alpha'])
    ->assertCreated();
```

## 3. Test declared operations, effects, scopes, and events

```php
$app->assertHasOperation('<domain>:<verb>')
    ->assertOperationMutates('<domain>:<verb>')
    ->assertOperationRequiresScopes('<domain>:<verb>', ['<domain>:write']);

$app->actingAsScopes('u1', ['<domain>:read'])
    ->runOperation('<domain>:<verb>', ['name' => 'Alpha'])
    ->assertRefused('scope_denied');

$app->actingAsScopes('u1', ['<domain>:write'])
    ->runOperation('<domain>:<verb>', ['name' => 'Alpha'])
    ->assertOk()
    ->assertResultPath('ok', true);

$app->events()->assertDispatched('operation.executed');
```
