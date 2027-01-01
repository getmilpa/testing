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

use Milpa\Interfaces\Clock;
use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;

final readonly class SampleController
{
    public function __construct(
        private Clock $clock,
        private ResponseFactoryInterface $responses,
        private StreamFactoryInterface $streams,
    ) {
    }

    public function ping(ServerRequestInterface $request): ResponseInterface
    {
        return new Response(
            200,
            [
                'Content-Type' => 'application/json',
                'X-Service' => 'sample',
            ],
            json_encode([
                'ok' => true,
                'now' => $this->clock->now(),
                'query' => $request->getQueryParams(),
                'actor' => $request->getAttribute('milpa.actor'),
                'trace' => $request->getHeaderLine('X-Trace'),
            ], \JSON_THROW_ON_ERROR),
        );
    }

    public function echo(ServerRequestInterface $request): ResponseInterface
    {
        $raw = (string) $request->getBody();
        $payload = $raw !== '' ? json_decode($raw, true, 512, \JSON_THROW_ON_ERROR) : [];

        $json = json_encode([
            'ok' => true,
            'method' => $request->getMethod(),
            'payload' => $payload,
            'nested' => ['items' => [['label' => 'first']]],
        ], \JSON_THROW_ON_ERROR);

        return $this->responses->createResponse(201)
            ->withHeader('Content-Type', 'application/json')
            ->withBody($this->streams->createStream($json));
    }

    public function remove(ServerRequestInterface $request): ResponseInterface
    {
        return new Response(204);
    }

    public function badRequest(ServerRequestInterface $request): ResponseInterface
    {
        return new Response(
            400,
            ['Content-Type' => 'application/json'],
            json_encode(['ok' => false, 'code' => 'invalid_input'], \JSON_THROW_ON_ERROR),
        );
    }

    public function plain(ServerRequestInterface $request): ResponseInterface
    {
        return new Response(200, ['Content-Type' => 'text/plain'], 'hello plain world');
    }

    public function scalarJson(ServerRequestInterface $request): ResponseInterface
    {
        return new Response(200, ['Content-Type' => 'application/json'], '42');
    }

    public function privateAction(ServerRequestInterface $request): ResponseInterface
    {
        return new Response(
            200,
            ['Content-Type' => 'application/json'],
            json_encode(['ok' => true, 'secret' => 'vault'], \JSON_THROW_ON_ERROR),
        );
    }
}
