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
 * Immutable record of a single event dispatched through {@see TestEventRecorder}.
 */
final readonly class RecordedEvent
{
    /**
     * @param string               $name    event name as dispatched
     * @param array<string, mixed> $payload payload passed to subscribers
     * @param bool                 $async   whether deferred/async dispatch was requested
     */
    public function __construct(
        public string $name,
        public array $payload,
        public bool $async,
    ) {
    }
}
