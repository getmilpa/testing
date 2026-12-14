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

use PHPUnit\Framework\Assert;

/**
 * Bridges fluent contract assertions to {@see Assert} when PHPUnit is loaded so every assertion counts
 * natively in PHPUnit reports, falling back to {@see ContractAssertionException} in standalone scripts.
 */
final class AssertsContracts
{
    private function __construct()
    {
    }

    /**
     * Asserts strict identity (`===`) between `$expected` and `$actual`.
     */
    public static function same(mixed $expected, mixed $actual, string $message = '', bool $usePhpUnit = true): void
    {
        if ($usePhpUnit && class_exists(Assert::class)) {
            Assert::assertSame($expected, $actual, $message);

            return;
        }

        if ($expected !== $actual) {
            throw new ContractAssertionException($message !== '' ? $message : \sprintf(
                'Expected %s, got %s.',
                self::format($expected),
                self::format($actual),
            ));
        }
    }

    /**
     * Asserts that `$condition` is strictly `true`.
     */
    public static function isTrue(bool $condition, string $message = '', bool $usePhpUnit = true): void
    {
        if ($usePhpUnit && class_exists(Assert::class)) {
            Assert::assertTrue($condition, $message);

            return;
        }

        if (!$condition) {
            throw new ContractAssertionException($message !== '' ? $message : 'Failed asserting that condition is true.');
        }
    }

    /**
     * Asserts that `$condition` is strictly `false`.
     */
    public static function isFalse(bool $condition, string $message = '', bool $usePhpUnit = true): void
    {
        if ($usePhpUnit && class_exists(Assert::class)) {
            Assert::assertFalse($condition, $message);

            return;
        }

        if ($condition) {
            throw new ContractAssertionException($message !== '' ? $message : 'Failed asserting that condition is false.');
        }
    }

    /**
     * Asserts that `$haystack` contains `$needle`.
     */
    public static function stringContains(string $needle, string $haystack, string $message = '', bool $usePhpUnit = true): void
    {
        if ($usePhpUnit && class_exists(Assert::class)) {
            Assert::assertStringContainsString($needle, $haystack, $message);

            return;
        }

        if (!str_contains($haystack, $needle)) {
            throw new ContractAssertionException($message !== '' ? $message : \sprintf(
                'Failed asserting that "%s" contains "%s".',
                $haystack,
                $needle,
            ));
        }
    }

    /**
     * Unconditionally fails the active assertion with `$message`.
     */
    public static function fail(string $message, bool $usePhpUnit = true): never
    {
        if ($usePhpUnit && class_exists(Assert::class)) {
            Assert::fail($message);
        }

        throw new ContractAssertionException($message);
    }

    /**
     * Resolves a dot-separated path inside an array; returns `[found, value]`.
     *
     * @param array<mixed, mixed> $data
     *
     * @return array{0: bool, 1: mixed}
     */
    public static function resolvePath(array $data, string $dotPath): array
    {
        $segments = explode('.', $dotPath);
        $cursor = $data;
        foreach ($segments as $segment) {
            if (!\is_array($cursor)) {
                return [false, null];
            }
            if (\array_key_exists($segment, $cursor)) {
                $cursor = $cursor[$segment];

                continue;
            }
            if (ctype_digit($segment) && \array_key_exists((int) $segment, $cursor)) {
                $cursor = $cursor[(int) $segment];

                continue;
            }

            return [false, null];
        }

        return [true, $cursor];
    }

    private static function format(mixed $value): string
    {
        if (\is_scalar($value) || $value === null) {
            return var_export($value, true);
        }

        return json_encode($value) ?: get_debug_type($value);
    }
}
