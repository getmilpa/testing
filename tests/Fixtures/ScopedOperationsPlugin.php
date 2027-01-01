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
        $persistent = new EffectProfile(
            mutation: Mutation::Persistent,
            externality: Externality::None,
            reversibility: Reversibility::Compensatable,
            authority: Authority::WriteAsUser,
            subject: Subject::Data,
        );

        return [
            new Operation(
                name: 'items:create',
                description: 'Creates an item when items:write is held.',
                handler: function (array $input, ?InvocationContext $context = null): array {
                    $this->recorder()->record('items:create', $input, $context);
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
                effects: $persistent,
            ),
            new Operation(
                name: 'agent:inspect',
                description: 'Inspects an agent when agent:read OR agent:answer is held.',
                handler: function (array $input, ?InvocationContext $context = null): array {
                    $this->recorder()->record('agent:inspect', $input, $context);

                    return ['ok' => true, 'inspected' => true, 'actor' => $context?->actor];
                },
                mutating: false,
                scopes: ['agent:read', 'agent:answer'],
                effects: EffectProfile::readOnly(),
            ),
            new Operation(
                name: 'crm:publish',
                description: 'Publishes a record governed by a namespaced permission.',
                handler: function (array $input, ?InvocationContext $context = null): array {
                    $this->recorder()->record('crm:publish', $input, $context);

                    return ['ok' => true, 'published' => true, 'actor' => $context?->actor];
                },
                mutating: true,
                permission: 'crm.items:publish',
                effects: $persistent,
            ),
            new Operation(
                name: 'items:archive',
                description: 'Archives an item governed by an un-namespaced permission.',
                handler: function (array $input, ?InvocationContext $context = null): array {
                    $this->recorder()->record('items:archive', $input, $context);

                    return ['ok' => true, 'archived' => true, 'actor' => $context?->actor];
                },
                mutating: true,
                permission: 'items:archive',
                effects: $persistent,
            ),
            new Operation(
                name: 'items:bad_perm',
                description: 'Operation carrying a malformed permission string.',
                handler: function (array $input, ?InvocationContext $context = null): array {
                    $this->recorder()->record('items:bad_perm', $input, $context);

                    return ['ok' => true];
                },
                mutating: false,
                permission: 'not-a-valid-permission',
                effects: EffectProfile::readOnly(),
            ),
            new Operation(
                name: 'items:bad_perm_colon',
                description: 'Operation carrying a double-colon malformed permission string.',
                handler: function (array $input, ?InvocationContext $context = null): array {
                    $this->recorder()->record('items:bad_perm_colon', $input, $context);

                    return ['ok' => true];
                },
                mutating: false,
                permission: 'crm:items:publish',
                effects: EffectProfile::readOnly(),
            ),
            new Operation(
                name: 'items:bad_perm_dot',
                description: 'Operation carrying a leading-dot malformed permission string.',
                handler: function (array $input, ?InvocationContext $context = null): array {
                    $this->recorder()->record('items:bad_perm_dot', $input, $context);

                    return ['ok' => true];
                },
                mutating: false,
                permission: '.items:publish',
                effects: EffectProfile::readOnly(),
            ),
            new Operation(
                name: 'items:bad_perm_empty_ns',
                description: 'Operation carrying a double-dot malformed permission string.',
                handler: function (array $input, ?InvocationContext $context = null): array {
                    $this->recorder()->record('items:bad_perm_empty_ns', $input, $context);

                    return ['ok' => true];
                },
                mutating: false,
                permission: 'org..items:publish',
                effects: EffectProfile::readOnly(),
            ),
            new Operation(
                name: 'items:bad_perm_space',
                description: 'Operation carrying whitespace in a malformed permission string.',
                handler: function (array $input, ?InvocationContext $context = null): array {
                    $this->recorder()->record('items:bad_perm_space', $input, $context);

                    return ['ok' => true];
                },
                mutating: false,
                permission: 'crm.items: publish',
                effects: EffectProfile::readOnly(),
            ),
            new Operation(
                name: 'items:public',
                description: 'Unscoped and unpermissioned operation with optional attribution.',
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
