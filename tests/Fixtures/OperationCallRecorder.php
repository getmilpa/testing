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

namespace Milpa\Testing\Tests\Fixtures;

use Milpa\Command\InvocationContext;

final class OperationCallRecorder
{
    /** @var list<array{operation: string, input: array<string, mixed>, context: ?InvocationContext}> */
    public array $calls = [];

    /**
     * @param array<string, mixed> $input
     */
    public function record(string $operation, array $input, ?InvocationContext $context): void
    {
        $this->calls[] = [
            'operation' => $operation,
            'input' => $input,
            'context' => $context,
        ];
    }
}
