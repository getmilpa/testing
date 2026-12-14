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

use Milpa\Testing\AssertsContracts;
use Milpa\Testing\ContractAssertionException;
use PHPUnit\Framework\TestCase;

final class AssertsContractsTest extends TestCase
{
    public function testStandalonePassPathsSucceedWithoutThrowing(): void
    {
        AssertsContracts::same(1, 1, usePhpUnit: false);
        AssertsContracts::isTrue(true, usePhpUnit: false);
        AssertsContracts::isFalse(false, usePhpUnit: false);
        AssertsContracts::stringContains('abc', 'xxabcyy', usePhpUnit: false);

        self::assertSame([true, 'v'], AssertsContracts::resolvePath(['a' => ['b' => 'v']], 'a.b'));
        self::assertSame([true, 'two'], AssertsContracts::resolvePath(['list' => ['one', 'two']], 'list.1'));
        self::assertSame([false, null], AssertsContracts::resolvePath(['a' => 'scalar'], 'a.b'));
        self::assertSame([false, null], AssertsContracts::resolvePath(['a' => []], 'a.missing'));
    }

    public function testStandaloneSameThrowsContractAssertionExceptionWithFormattedValues(): void
    {
        try {
            AssertsContracts::same(['a' => 1], null, usePhpUnit: false);
            self::fail('Expected ContractAssertionException.');
        } catch (ContractAssertionException $e) {
            self::assertStringContainsString('{"a":1}', $e->getMessage());
            self::assertStringContainsString('NULL', $e->getMessage());
        }
    }

    public function testStandaloneIsTrueThrowsContractAssertionException(): void
    {
        $this->expectException(ContractAssertionException::class);
        $this->expectExceptionMessage('Failed asserting that condition is true.');
        AssertsContracts::isTrue(false, usePhpUnit: false);
    }

    public function testStandaloneIsFalseThrowsContractAssertionException(): void
    {
        $this->expectException(ContractAssertionException::class);
        $this->expectExceptionMessage('Failed asserting that condition is false.');
        AssertsContracts::isFalse(true, usePhpUnit: false);
    }

    public function testStandaloneStringContainsThrowsContractAssertionException(): void
    {
        $this->expectException(ContractAssertionException::class);
        $this->expectExceptionMessage('contains "needle"');
        AssertsContracts::stringContains('needle', 'haystack', usePhpUnit: false);
    }

    public function testStandaloneFailThrowsContractAssertionException(): void
    {
        $this->expectException(ContractAssertionException::class);
        $this->expectExceptionMessage('explicit failure');
        AssertsContracts::fail('explicit failure', usePhpUnit: false);
    }
}
