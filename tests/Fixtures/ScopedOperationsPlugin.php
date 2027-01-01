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

use Milpa\Attributes\PluginMetadata;
use Milpa\Command\CommandProvider;
use Milpa\Command\Effect\Authority;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Effect\Externality;
use Milpa\Command\Effect\Mutation;
use Milpa\Command\Effect\Reversibility;
use Milpa\Command\Effect\Subject;
use Milpa\Command\InvocationContext;
use Milpa\Command\Operation;
use Milpa\Interfaces\Di\DIContainerInterface;
use Milpa\Interfaces\Event\MilpaEventDispatcherInterface;
use Milpa\Interfaces\Plugin\PluginInterface;
use Milpa\Plugin\PluginBase;

#[PluginMetadata(
    version: '0.1.0',
    author: 'TeamX Agency',
    site: 'https://github.com/getmilpa/testing',
    name: 'ScopedOperations',
    type: 'Command',
)]
final class ScopedOperationsPlugin extends PluginBase implements PluginInterface, CommandProvider
{
    public const RECORDER_SERVICE = 'scoped_operations.recorder';

    public function __construct(DIContainerInterface $container)
    {
        parent::__construct($container);
    }

    public function boot(): void
    {
        if (!$this->container->has(self::RECORDER_SERVICE)) {
            $this->registerService(self::RECORDER_SERVICE, new OperationCallRecorder());
        }
    }

    public function install(): void
    {
    }

    public function uninstall(): void
    {
    }

    public function enable(): void
    {
    }

    public function disable(): void
    {
    }

    /**
     * @return list<Operation>
     */
    public function operations(): array
    {
        return [
            new Operation(
                name: 'items:create',
                description: 'Creates an item when items:write is held.',
                handler: function (array $input, ?InvocationContext $context = null): array {
                    $recorder = $this->recorder();
                    $recorder->record('items:create', $input, $context);
                    /** @var MilpaEventDispatcherInterface $events */
                    $events = $this->container->get(MilpaEventDispatcherInterface::class);
                    $events->dispatch('items.created', ['name' => $input['name'] ?? null]);

                    return [
                        'ok' => true,
                        'created' => $input['name'] ?? '',
                        'actor' => $context?->actor,
                    ];
                },
                mutating: true,
                scopes: ['items:write'],
                effects: new EffectProfile(
                    mutation: Mutation::Persistent,
                    externality: Externality::None,
                    reversibility: Reversibility::Compensatable,
                    authority: Authority::WriteAsUser,
                    subject: Subject::Data,
                ),
            ),
            new Operation(
                name: 'items:transfer',
                description: 'Transfers an item requiring both a:write and b:write.',
                handler: function (array $input, ?InvocationContext $context = null): array {
                    $this->recorder()->record('items:transfer', $input, $context);

                    return ['ok' => true, 'transferred' => true];
                },
                mutating: true,
                scopes: ['a:write', 'b:write'],
                effects: new EffectProfile(
                    mutation: Mutation::Persistent,
                    externality: Externality::None,
                    reversibility: Reversibility::Compensatable,
                    authority: Authority::WriteAsUser,
                    subject: Subject::Data,
                ),
            ),
            new Operation(
                name: 'items:public',
                description: 'Unscoped operation with optional attribution.',
                handler: function (array $input, ?InvocationContext $context = null): array {
                    $this->recorder()->record('items:public', $input, $context);

                    return ['ok' => true, 'actor' => $context?->actor];
                },
                mutating: false,
                scopes: [],
                effects: EffectProfile::readOnly(),
            ),
        ];
    }

    private function recorder(): OperationCallRecorder
    {
        /** @var OperationCallRecorder $recorder */
        $recorder = $this->container->get(self::RECORDER_SERVICE);

        return $recorder;
    }
}
