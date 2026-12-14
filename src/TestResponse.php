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
     * Asserts that the raw response body contains `$needle`.
     */
    public function assertBodyContains(string $needle): self
    {
        AssertsContracts::stringContains($needle, $this->body());

        return $this;
    }
}
