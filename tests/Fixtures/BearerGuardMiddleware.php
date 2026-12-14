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

use Nyholm\Psr7\Response;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final readonly class BearerGuardMiddleware implements MiddlewareInterface
{
    public function __construct(
        private string $expectedToken = 'valid-token',
    ) {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $header = $request->getHeaderLine('Authorization');
        if (!str_starts_with($header, 'Bearer ')) {
            return new Response(
                401,
                ['Content-Type' => 'application/json'],
                json_encode(['ok' => false, 'code' => 'unauthorized'], \JSON_THROW_ON_ERROR),
            );
        }

        $token = substr($header, 7);
        if (!hash_equals($this->expectedToken, $token)) {
            return new Response(
                403,
                ['Content-Type' => 'application/json'],
                json_encode(['ok' => false, 'code' => 'forbidden'], \JSON_THROW_ON_ERROR),
            );
        }

        return $handler->handle($request);
    }
}
