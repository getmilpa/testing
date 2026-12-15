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

use Milpa\Command\Operation;
use Throwable;

/**
 * Typed outcome of invoking an {@see Operation} through {@see TestApp::runOperation()}, carrying
 * the return value, any thrown exception, execution timing, and fluent contract assertions.
 */
final readonly class OperationOutcome
{
    public function __construct(
        public Operation $operation,
        public mixed $result,
        public ?Throwable $exception,
        public float $durationMs,
    ) {
    }

    /**
     * Whether the operation completed without throwing an exception.
     */
    public function succeeded(): bool
    {
        return $this->exception === null;
    }

    /**
     * Whether the operation threw an exception.
     */
    public function failed(): bool
    {
        return $this->exception !== null;
    }

    /**
     * Returns the operation result as an array, failing the assertion if the result is not an array.
     *
     * @return array<mixed, mixed>
     */
    public function asArray(): array
    {
        $this->assertSucceeded();
        if (!\is_array($this->result)) {
            AssertsContracts::fail(\sprintf(
                'Expected operation "%s" to return array, got %s.',
                $this->operation->name,
                get_debug_type($this->result),
            ));
        }

        return $this->result;
    }

    /**
     * Asserts that the operation completed without throwing.
     */
    public function assertSucceeded(): self
    {
        AssertsContracts::isTrue(
            $this->exception === null,
            $this->exception !== null
                ? \sprintf('Operation "%s" threw %s: %s', $this->operation->name, $this->exception::class, $this->exception->getMessage())
                : '',
        );

        return $this;
    }

    /**
     * Asserts that the operation succeeded and returned an array carrying `'ok' => true`.
     */
    public function assertOk(): self
    {
        $payload = $this->asArray();
        AssertsContracts::same(
            true,
            $payload['ok'] ?? null,
            \sprintf('Expected operation "%s" to return ok=true; got %s', $this->operation->name, json_encode($payload) ?: ''),
        );

        return $this;
    }

    /**
     * Asserts that the operation completed cleanly with `'ok' => false` (and optionally matching `'code'`).
     */
    public function assertRefused(?string $expectedCode = null): self
    {
        $payload = $this->asArray();
        AssertsContracts::same(
            false,
            $payload['ok'] ?? null,
            \sprintf('Expected operation "%s" to refuse (ok=false); got %s', $this->operation->name, json_encode($payload) ?: ''),
        );

        if ($expectedCode !== null) {
            $nestedError = \is_array($payload['error'] ?? null) ? ($payload['error']['code'] ?? null) : null;
            $actualCode = $payload['code'] ?? $payload['errorCode'] ?? $nestedError;
            AssertsContracts::same(
                $expectedCode,
                $actualCode,
                \sprintf('Expected refusal code "%s" from operation "%s".', $expectedCode, $this->operation->name),
            );
        }

        return $this;
    }

    /**
     * Asserts that the operation threw an instance of `$exceptionClass`.
     *
     * @param class-string<Throwable> $exceptionClass
     */
    public function assertThrown(string $exceptionClass): self
    {
        AssertsContracts::isTrue(
            $this->exception instanceof $exceptionClass,
            $this->exception === null
                ? \sprintf('Expected operation "%s" to throw %s, but it succeeded.', $this->operation->name, $exceptionClass)
                : \sprintf('Expected operation "%s" to throw %s, got %s.', $this->operation->name, $exceptionClass, $this->exception::class),
        );

        return $this;
    }

    /**
     * Asserts that dot-separated path `$dotPath` exists in the array result and strictly equals `$expected`.
     */
    public function assertResultPath(string $dotPath, mixed $expected): self
    {
        $payload = $this->asArray();
        [$found, $value] = AssertsContracts::resolvePath($payload, $dotPath);
        AssertsContracts::isTrue(
            $found,
            \sprintf('Expected result path "%s" from operation "%s".', $dotPath, $this->operation->name),
        );
        AssertsContracts::same($expected, $value, \sprintf('Result path "%s" mismatch on "%s".', $dotPath, $this->operation->name));

        return $this;
    }
}
