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

use Psr\Http\Message\ResponseInterface;

/**
 * Immutable test wrapper over a PSR-7 {@see ResponseInterface} with fluent HTTP, header, cookie,
 * and JSON contract assertions.
 */
final readonly class TestResponse
{
    public function __construct(
        private ResponseInterface $response,
    ) {
    }

    /**
     * HTTP status code returned by the handler.
     */
    public function status(): int
    {
        return $this->response->getStatusCode();
    }

    /**
     * Raw response body read cleanly from the start of the PSR-7 stream.
     */
    public function body(): string
    {
        $stream = $this->response->getBody();
        if ($stream->isSeekable()) {
            $stream->rewind();
        }

        return (string) $stream;
    }

    /**
     * Decodes the response body as a JSON object/array, failing the assertion if the body is not JSON.
     *
     * @return array<mixed, mixed>
     */
    public function json(): array
    {
        $raw = $this->body();
        try {
            $decoded = json_decode($raw, true, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            AssertsContracts::fail(\sprintf('Response body is not valid JSON (%s): %s', $e->getMessage(), $raw));
        }

        if (!\is_array($decoded)) {
            AssertsContracts::fail(\sprintf('Expected JSON object or array response, got %s.', get_debug_type($decoded)));
        }

        return $decoded;
    }

    /**
     * Returns the comma-joined header line for `$name`.
     */
    public function header(string $name): string
    {
        return $this->response->getHeaderLine($name);
    }

    /**
     * Whether the response carries header `$name`.
     */
    public function hasHeader(string $name): bool
    {
        return $this->response->hasHeader($name);
    }

    /**
     * Underlying PSR-7 response.
     */
    public function raw(): ResponseInterface
    {
        return $this->response;
    }

    /**
     * Asserts that the response has HTTP status `$expected`.
     */
    public function assertStatus(int $expected): self
    {
        AssertsContracts::same(
            $expected,
            $this->status(),
            \sprintf('Expected HTTP status %d, got %d. Body: %s', $expected, $this->status(), $this->body()),
        );

        return $this;
    }

    /**
     * Asserts HTTP 200 OK.
     */
    public function assertOk(): self
    {
        return $this->assertStatus(200);
    }

    /**
     * Asserts HTTP 201 Created.
     */
    public function assertCreated(): self
    {
        return $this->assertStatus(201);
    }

    /**
     * Asserts HTTP 204 No Content.
     */
    public function assertNoContent(): self
    {
        return $this->assertStatus(204);
    }

    /**
     * Asserts HTTP 400 Bad Request.
     */
    public function assertBadRequest(): self
    {
        return $this->assertStatus(400);
    }

    /**
     * Asserts HTTP 401 Unauthorized.
     */
    public function assertUnauthorized(): self
    {
        return $this->assertStatus(401);
    }

    /**
     * Asserts HTTP 403 Forbidden.
     */
    public function assertForbidden(): self
    {
        return $this->assertStatus(403);
    }

    /**
     * Asserts HTTP 404 Not Found.
     */
    public function assertNotFound(): self
    {
        return $this->assertStatus(404);
    }

    /**
     * Asserts HTTP 405 Method Not Allowed.
     */
    public function assertMethodNotAllowed(): self
    {
        return $this->assertStatus(405);
    }

    /**
     * Asserts HTTP 409 Conflict (domain refusal / `ok: false` operation verdict).
     */
    public function assertConflict(): self
    {
        return $this->assertStatus(409);
    }

    /**
     * Asserts HTTP 422 Unprocessable Entity (schema validation / coercion failure).
     */
    public function assertUnprocessable(): self
    {
        return $this->assertStatus(422);
    }

    /**
     * Asserts HTTP 429 Too Many Requests (rate limit exceeded).
     */
    public function assertTooManyRequests(): self
    {
        return $this->assertStatus(429);
    }

    /**
     * Asserts that header `$name` is present and matches `$expected` when supplied.
     */
    public function assertHeader(string $name, ?string $expected = null): self
    {
        AssertsContracts::isTrue(
            $this->hasHeader($name),
            \sprintf('Expected response header "%s" to be present.', $name),
        );

        if ($expected !== null) {
            AssertsContracts::same(
                $expected,
                $this->header($name),
                \sprintf('Expected header "%s" to equal "%s", got "%s".', $name, $expected, $this->header($name)),
            );
        }

        return $this;
    }

    /**
     * Asserts that header `$name` is absent.
     */
    public function assertHeaderMissing(string $name): self
    {
        AssertsContracts::isFalse(
            $this->hasHeader($name),
            \sprintf('Expected response header "%s" to be absent, got "%s".', $name, $this->header($name)),
        );

        return $this;
    }

    /**
     * Asserts that the response emits no `Set-Cookie` header (stateless endpoint invariant).
     */
    public function assertNoCookies(): self
    {
        return $this->assertHeaderMissing('Set-Cookie');
    }

    /**
     * Asserts that every key-value pair in `$expectedSubset` matches strictly inside the decoded JSON response.
     *
     * @param array<string, mixed> $expectedSubset
     */
    public function assertJson(array $expectedSubset): self
    {
        $actual = $this->json();
        foreach ($expectedSubset as $key => $expectedValue) {
            AssertsContracts::isTrue(
                \array_key_exists($key, $actual),
                \sprintf('Expected JSON key "%s" in response: %s', $key, $this->body()),
            );
            AssertsContracts::same(
                $expectedValue,
                $actual[$key],
                \sprintf('JSON key "%s" mismatch.', $key),
            );
        }

        return $this;
    }

    /**
     * Asserts that the dot-separated JSON path `$dotPath` exists and strictly equals `$expected`.
     */
    public function assertJsonPath(string $dotPath, mixed $expected): self
    {
        $actual = $this->json();
        [$found, $value] = AssertsContracts::resolvePath($actual, $dotPath);
        AssertsContracts::isTrue(
            $found,
            \sprintf('Expected JSON path "%s" to exist in response: %s', $dotPath, $this->body()),
        );
        AssertsContracts::same($expected, $value, \sprintf('JSON path "%s" mismatch.', $dotPath));

        return $this;
    }

    /**
     * Asserts that the JSON response carries validation errors mentioning every field in `$fields`.
     *
     * Supports both Milpa's `{"errors": ["missing required field 'email'", ...]}` list shape and
     * associative `{"errors": {"email": [...]}}` field maps.
     *
     * @param list<string> $fields
     */
    public function assertJsonValidationErrors(array $fields): self
    {
        $actual = $this->json();
        AssertsContracts::isTrue(
            \array_key_exists('errors', $actual) && \is_array($actual['errors']),
            \sprintf('Expected JSON response to contain an "errors" array. Body: %s', $this->body()),
        );

        /** @var array<int|string, mixed> $errors */
        $errors = $actual['errors'];

        foreach ($fields as $field) {
            if (\array_key_exists($field, $errors)) {
                AssertsContracts::isTrue(true);

                continue;
            }

            $matched = false;
            foreach ($errors as $entry) {
                if (\is_string($entry) && (
                    str_contains($entry, "'{$field}'")
                    || str_contains($entry, "\"{$field}\"")
                    || str_starts_with($entry, $field . ':')
                    || preg_match('/\b' . preg_quote($field, '/') . '\b/', $entry) === 1
                )) {
                    $matched = true;

                    break;
                }
            }

            AssertsContracts::isTrue(
                $matched,
                \sprintf('Expected validation error for field "%s" in errors: %s', $field, $this->body()),
            );
        }

        return $this;
    }

    /**
     * Asserts that the JSON array at `$dotPath` (or the root JSON array when `$dotPath` is null) has `$expected` items.
     */
    public function assertJsonCount(int $expected, ?string $dotPath = null): self
    {
        $actual = $this->json();
        if ($dotPath === null) {
            $target = $actual;
        } else {
            [$found, $target] = AssertsContracts::resolvePath($actual, $dotPath);
            AssertsContracts::isTrue(
                $found,
                \sprintf('Expected JSON path "%s" to exist in response: %s', $dotPath, $this->body()),
            );
        }

        AssertsContracts::isTrue(
            \is_array($target),
            \sprintf('Expected JSON %s to be an array, got %s.', $dotPath === null ? 'root' : '"' . $dotPath . '"', get_debug_type($target)),
        );
        /** @var array<mixed, mixed> $target */
        AssertsContracts::same(
            $expected,
            \count($target),
            \sprintf(
                'Expected JSON %s to have %d item(s), got %d.',
                $dotPath === null ? 'root' : '"' . $dotPath . '"',
                $expected,
                \count($target),
            ),
        );

        return $this;
    }

    /**
     * Asserts that the decoded JSON response matches `$structure` recursively.
     *
     * Supports scalar key names (`['id', 'name']`), nested objects (`['user' => ['id', 'email']]`),
     * and list wildcards (`['items' => ['*' => ['id', 'title']]]`).
     *
     * @param array<int|string, mixed>      $structure
     * @param array<int|string, mixed>|null $data
     */
    public function assertJsonStructure(array $structure, ?array $data = null): self
    {
        $target = $data ?? $this->json();
        $this->checkStructure($structure, $target, '');

        return $this;
    }

    /**
     * Asserts that the raw response body contains `$needle`.
     */
    public function assertBodyContains(string $needle): self
    {
        AssertsContracts::stringContains($needle, $this->body());

        return $this;
    }

    /**
     * @param array<int|string, mixed> $structure
     * @param array<int|string, mixed> $data
     */
    private function checkStructure(array $structure, array $data, string $prefix): void
    {
        foreach ($structure as $key => $value) {
            if ($key === '*' && \is_array($value)) {
                AssertsContracts::isTrue(
                    array_is_list($data),
                    \sprintf('Expected JSON list at "%s" for wildcard structure check.', $prefix === '' ? '$' : $prefix),
                );
                foreach ($data as $index => $item) {
                    $itemPath = ($prefix === '' ? '$' : $prefix) . '.' . $index;
                    AssertsContracts::isTrue(
                        \is_array($item),
                        \sprintf('Expected object/array at "%s", got %s.', $itemPath, get_debug_type($item)),
                    );
                    /** @var array<int|string, mixed> $item */
                    $this->checkStructure($value, $item, $itemPath);
                }

                continue;
            }

            if (\is_string($key) && \is_array($value)) {
                $path = $prefix === '' ? $key : $prefix . '.' . $key;
                AssertsContracts::isTrue(
                    \array_key_exists($key, $data),
                    \sprintf('Expected JSON key "%s" in response: %s', $path, $this->body()),
                );
                AssertsContracts::isTrue(
                    \is_array($data[$key]),
                    \sprintf('Expected JSON key "%s" to be an object/array, got %s.', $path, get_debug_type($data[$key])),
                );
                /** @var array<int|string, mixed> $nested */
                $nested = $data[$key];
                $this->checkStructure($value, $nested, $path);

                continue;
            }

            $field = (string) $value;
            $path = $prefix === '' ? $field : $prefix . '.' . $field;
            AssertsContracts::isTrue(
                \array_key_exists($field, $data),
                \sprintf('Expected JSON key "%s" in response: %s', $path, $this->body()),
            );
        }
    }
}
