<?php
declare(strict_types=1);

namespace Library\Tests\Unit\Http;

use Library\Bootstrap\ApplicationFactory;
use Library\Configuration\Options\CorsOptions;
use Library\Configuration\Options\LoggingOptions;
use Library\Tests\Support\TestConfiguration;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;

final class CorsMiddlewareTest extends TestCase
{
    private const string ORIGIN = 'http://localhost:10000';

    private function app(bool $credentials = true): App
    {
        $cors = new CorsOptions(
            true, [self::ORIGIN], ['GET', 'POST'], ['Authorization', 'Content-Type'],
            ['X-Request-ID'], $credentials, 600
        );
        $logging = new LoggingOptions('library', 'critical', 'stderr', 'json', dirname(__DIR__, 3));

        return ApplicationFactory::fromConfiguration(TestConfiguration::create(logging: $logging, cors: $cors));
    }

    private function preflight(): ServerRequestInterface
    {
        return (new ServerRequestFactory())->createServerRequest('OPTIONS', '/api/health')
            ->withHeader('Origin', self::ORIGIN)
            ->withHeader('Access-Control-Request-Method', 'POST')
            ->withHeader('Access-Control-Request-Headers', 'authorization, Content-Type');
    }

    public function testPreflightBypassesRoutingAndKeepsRequestId(): void
    {
        $response = $this->app()->handle($this->preflight());

        self::assertSame(204, $response->getStatusCode());
        self::assertSame('', (string) $response->getBody());
        self::assertNotEmpty($response->getHeaderLine('X-Request-ID'));
        self::assertSame(self::ORIGIN, $response->getHeaderLine('Access-Control-Allow-Origin'));
        self::assertSame('true', $response->getHeaderLine('Access-Control-Allow-Credentials'));
        self::assertSame('GET, POST', $response->getHeaderLine('Access-Control-Allow-Methods'));
        self::assertSame('Authorization, Content-Type', $response->getHeaderLine('Access-Control-Allow-Headers'));
        self::assertSame('600', $response->getHeaderLine('Access-Control-Max-Age'));
        self::assertStringContainsString('Origin', $response->getHeaderLine('Vary'));
    }

    public function testDisallowedPreflightGrantsNoPermission(): void
    {
        $app = $this->app();
        foreach ([
            'Origin' => 'http://localhost:5174',
            'Access-Control-Request-Method' => 'DELETE',
            'Access-Control-Request-Headers' => 'Authorization, X-Unknown',
        ] as $name => $value) {
            $response = $app->handle($this->preflight()->withHeader($name, $value));
            self::assertSame(204, $response->getStatusCode());
            self::assertFalse($response->hasHeader('Access-Control-Allow-Origin'));
            self::assertFalse($response->hasHeader('Access-Control-Allow-Credentials'));
        }
    }

    public function testCorsCoversSuccessAndProblemDetails(): void
    {
        $app = $this->app();
        $app->get('/failure', function (): never {
            throw new RuntimeException('synthetic');
        });

        foreach ([200 => '/api/health', 404 => '/missing', 500 => '/failure'] as $status => $path) {
            $request = (new ServerRequestFactory())->createServerRequest('GET', $path);
            $response = $app->handle($request->withHeader('Origin', self::ORIGIN));
            self::assertSame($status, $response->getStatusCode());
            self::assertSame(self::ORIGIN, $response->getHeaderLine('Access-Control-Allow-Origin'));
            self::assertSame('true', $response->getHeaderLine('Access-Control-Allow-Credentials'));
            self::assertSame('X-Request-ID', $response->getHeaderLine('Access-Control-Expose-Headers'));
            self::assertContains('Origin', $response->getHeader('Vary'));
        }
    }

    public function testUntrustedOrMissingOriginLeavesPublicRouteAccessibleWithoutCors(): void
    {
        $app = $this->app();
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/health');
        foreach ([null, 'null', 'https://localhost:10000', 'http://localhost.example:10000'] as $origin) {
            $response = $app->handle($origin === null ? $request : $request->withHeader('Origin', $origin));
            self::assertSame(200, $response->getStatusCode());
            self::assertFalse($response->hasHeader('Access-Control-Allow-Origin'));
            self::assertContains('Origin', $response->getHeader('Vary'));
        }
    }

    public function testCredentialsCanBeDisabledAndExistingVaryIsPreserved(): void
    {
        $app = $this->app(false);
        $app->get('/vary', function (ServerRequestInterface $request, ResponseInterface $response): ResponseInterface {
            return $response->withHeader('Vary', 'Accept');
        });
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/vary');
        $response = $app->handle($request->withHeader('Origin', self::ORIGIN));

        self::assertSame(self::ORIGIN, $response->getHeaderLine('Access-Control-Allow-Origin'));
        self::assertFalse($response->hasHeader('Access-Control-Allow-Credentials'));
        self::assertSame(['Accept', 'Origin'], $response->getHeader('Vary'));
    }

    public function testDisabledCorsAndOrdinaryOptionsReachRouting(): void
    {
        $disabled = ApplicationFactory::fromConfiguration(TestConfiguration::create());
        $response = $disabled->handle($this->preflight());
        self::assertSame(405, $response->getStatusCode());
        self::assertFalse($response->hasHeader('Access-Control-Allow-Origin'));

        $options = $this->preflight()->withoutHeader('Access-Control-Request-Method');
        self::assertSame(405, $this->app()->handle($options)->getStatusCode());
    }
}
