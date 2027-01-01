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
use Milpa\Command\Operation;
use Milpa\Http\HttpMethod;
use Milpa\Http\Routing\HandlerReference;
use Milpa\Http\Routing\Route;
use Milpa\Interfaces\Clock;
use Milpa\Interfaces\Di\DIContainerInterface;
use Milpa\Interfaces\Event\MilpaEventDispatcherInterface;
use Milpa\Interfaces\Plugin\PluginInterface;
use Milpa\Plugin\PluginBase;
use Milpa\Runtime\Config;
use Milpa\Runtime\Http\RouteProviderInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;

#[PluginMetadata(
    version: '0.1.0',
    author: 'TeamX Agency',
    site: 'https://github.com/getmilpa/testing',
    name: 'Sample',
    type: 'Mixed',
)]
final class SamplePlugin extends PluginBase implements PluginInterface, RouteProviderInterface, CommandProvider
{
    public function __construct(DIContainerInterface $container)
    {
        parent::__construct($container);
    }

    public function boot(): void
    {
        /** @var Clock $clock */
        $clock = $this->container->get(Clock::class);
        /** @var ResponseFactoryInterface $responses */
        $responses = $this->container->get(ResponseFactoryInterface::class);
        /** @var StreamFactoryInterface $streams */
        $streams = $this->container->get(StreamFactoryInterface::class);
        $this->registerService(SampleController::class, new SampleController($clock, $responses, $streams));

        if (!$this->container->has(BearerGuardMiddleware::class)) {
            $this->registerService(BearerGuardMiddleware::class, new BearerGuardMiddleware());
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
     * @return list<Route>
     */
    public function routes(): array
    {
        /** @var Config $config */
        $config = $this->container->get(Config::class);
        $brokenGuard = (bool) $config->get('broken_guard', false);

        $privateRoute = Route::get('/private', [SampleController::class, 'privateAction'], 'sample.private');
        if (!$brokenGuard) {
            $privateRoute = $privateRoute->withMiddleware([BearerGuardMiddleware::class]);
        }

        return [
            Route::get('/ping', [SampleController::class, 'ping'], 'sample.ping'),
            new Route(
                '/echo',
                [HttpMethod::POST, HttpMethod::PUT, HttpMethod::PATCH],
                'sample.echo',
                [],
                HandlerReference::of([SampleController::class, 'echo']),
            ),
            new Route(
                '/echo',
                HttpMethod::DELETE,
                'sample.delete',
                [],
                HandlerReference::of([SampleController::class, 'remove']),
            ),
            Route::get('/bad', [SampleController::class, 'badRequest'], 'sample.bad'),
            Route::get('/plain', [SampleController::class, 'plain'], 'sample.plain'),
            Route::get('/scalar', [SampleController::class, 'scalarJson'], 'sample.scalar'),
            $privateRoute,
        ];
    }

    /**
     * @return list<Operation>
     */
    public function operations(): array
    {
        return [
            new Operation(
                name: 'sample:ping',
                description: 'Read-only health probe.',
                handler: function (): array {
                    /** @var Clock $clock */
                    $clock = $this->container->get(Clock::class);
                    /** @var Config $config */
                    $config = $this->container->get(Config::class);
                    /** @var MilpaEventDispatcherInterface $events */
                    $events = $this->container->get(MilpaEventDispatcherInterface::class);
                    $events->dispatch('sample.pinged', ['tag' => $config->get('tag', 'default')]);

                    return [
                        'ok' => true,
                        'data' => [
                            'now' => $clock->now(),
                            'tag' => $config->get('tag', 'default'),
                        ],
                    ];
                },
                mutating: false,
                scopes: ['sample:read'],
                effects: EffectProfile::readOnly(),
            ),
            new Operation(
                name: 'sample:mutate',
                description: 'Mutating record creation.',
                handler: function (array $input): array {
                    $name = \is_string($input['name'] ?? null) ? trim($input['name']) : '';
                    if ($name === '') {
                        return ['ok' => false, 'code' => 'missing_name'];
                    }

                    /** @var MilpaEventDispatcherInterface $events */
                    $events = $this->container->get(MilpaEventDispatcherInterface::class);
                    $events->dispatch('sample.mutated', ['name' => $name]);

                    return ['ok' => true, 'created' => $name];
                },
                mutating: true,
                scopes: ['sample:write'],
                effects: new EffectProfile(
                    mutation: Mutation::Persistent,
                    externality: Externality::None,
                    reversibility: Reversibility::Compensatable,
                    authority: Authority::WriteAsUser,
                    subject: Subject::Data,
                ),
            ),
            new Operation(
                name: 'sample:boom',
                description: 'Always throws for error-path testing.',
                handler: static function (): never {
                    throw new \RuntimeException('simulated failure');
                },
                mutating: false,
            ),
            new Operation(
                name: 'sample:scalar',
                description: 'Returns a plain string rather than an array.',
                handler: static fn (): string => 'plain-string',
                mutating: false,
            ),
        ];
    }
}
