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

/**
 * Thrown when a fluent contract assertion fails outside a PHPUnit runner (or when assertions run standalone).
 */
final class ContractAssertionException extends \RuntimeException
{
}
