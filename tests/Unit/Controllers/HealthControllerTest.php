<?php
declare(strict_types=1);

namespace Library\Tests\Unit\Controllers;

use Library\Bootstrap\ApplicationFactory;
use Library\Tests\Support\TestConfiguration;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/** Exercise the public health endpoint through Slim with a PHP-DI container. */
final class HealthControllerTest extends TestCase
{
    /** Slim must resolve the invokable controller and return only the public status. */
    public function testHealthReturnsOkAsJson(): void
    {
        $app = ApplicationFactory::fromConfiguration(TestConfiguration::create());
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/health');

        $response = $app->handle($request);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame('{"status":"ok"}', (string) $response->getBody());
    }
}
