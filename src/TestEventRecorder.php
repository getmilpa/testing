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

use Milpa\Eventing\EventDispatcher;
use Milpa\Interfaces\Event\DeclaredEvents;
use Milpa\Interfaces\Event\EventDeclaration;
use Milpa\Interfaces\Event\MilpaEventDispatcherInterface;
use Psr\Log\NullLogger;

/**
 * Decorating {@see MilpaEventDispatcherInterface} that records every dispatched event while
 * delegating transparently to the real {@see EventDispatcher} (preserving {@see DeclaredEvents},
 * priorities, error isolation, and `InterceptionSlot` semantics).
 */
final class TestEventRecorder implements MilpaEventDispatcherInterface, DeclaredEvents
{
    private readonly EventDispatcher $inner;

    /** @var list<RecordedEvent> */
    private array $recorded = [];

    public function __construct(?EventDispatcher $inner = null)
    {
        $this->inner = $inner ?? new EventDispatcher(new NullLogger());
    }

    /**
     * Records the event and forwards dispatch to the underlying {@see EventDispatcher}.
     *
     * @param array<string, mixed> $payload
     */
    public function dispatch(string $eventName, array $payload = [], bool $async = false): void
    {
        $this->recorded[] = new RecordedEvent($eventName, $payload, $async);
        $this->inner->dispatch($eventName, $payload, $async);
    }

    /**
     * Delegates subscriber registration to the underlying {@see EventDispatcher}.
     */
    public function subscribe(string $eventName, callable $handler, int $priority = 0): void
    {
        $this->inner->subscribe($eventName, $handler, $priority);
    }

    /**
     * Returns all subscribers registered for `$eventName`.
     *
     * @return array<int, callable>
     */
    public function getSubscribers(string $eventName): array
    {
        return $this->inner->getSubscribers($eventName);
    }

    /**
     * Returns whether `$eventName` has any registered subscribers.
     */
    public function hasSubscribers(string $eventName): bool
    {
        return $this->inner->hasSubscribers($eventName);
    }

    /**
     * Delegates event declarations to the underlying {@see EventDispatcher}.
     */
    public function declare(EventDeclaration ...$events): void
    {
        $this->inner->declare(...$events);
    }

    /**
     * Returns all declared events on the underlying {@see EventDispatcher}.
     *
     * @return list<EventDeclaration>
     */
    public function declared(): array
    {
        return $this->inner->declared();
    }

    /**
     * Returns every unique event name dispatched so far.
     *
     * @return list<string>
     */
    public function dispatched(): array
    {
        return $this->inner->dispatched();
    }

    /**
     * Returns every recorded event in exact dispatch order.
     *
     * @return list<RecordedEvent>
     */
    public function all(): array
    {
        return $this->recorded;
    }

    /**
     * Returns all recorded occurrences of `$eventName`.
     *
     * @return list<RecordedEvent>
     */
    public function forEvent(string $eventName): array
    {
        $matches = [];
        foreach ($this->recorded as $event) {
            if ($event->name === $eventName) {
                $matches[] = $event;
            }
        }

        return $matches;
    }

    /**
     * Counts recorded events (all events when `$eventName` is `null`, or matching `$eventName`).
     */
    public function count(?string $eventName = null): int
    {
        if ($eventName === null) {
            return \count($this->recorded);
        }

        return \count($this->forEvent($eventName));
    }

    /**
     * Clears recorded events collected so far without altering registered subscribers.
     */
    public function reset(): void
    {
        $this->recorded = [];
    }

    /**
     * Asserts that `$eventName` was dispatched (and exactly `$times` times when specified).
     */
    public function assertDispatched(string $eventName, ?int $times = null): self
    {
        $actual = $this->count($eventName);
        if ($times === null) {
            AssertsContracts::isTrue(
                $actual > 0,
                \sprintf('Expected event "%s" to be dispatched at least once, got 0.', $eventName),
            );
        } else {
            AssertsContracts::same(
                $times,
                $actual,
                \sprintf('Expected event "%s" to be dispatched %d time(s), got %d.', $eventName, $times, $actual),
            );
        }

        return $this;
    }

    /**
     * Asserts that `$eventName` was never dispatched.
     */
    public function assertNotDispatched(string $eventName): self
    {
        $actual = $this->count($eventName);
        AssertsContracts::same(
            0,
            $actual,
            \sprintf('Expected event "%s" not to be dispatched, but it fired %d time(s).', $eventName, $actual),
        );

        return $this;
    }
}
