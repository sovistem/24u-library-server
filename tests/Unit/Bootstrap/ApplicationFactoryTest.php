<?php
declare(strict_types=1);

namespace Library\Tests\Unit\Bootstrap;

use Library\Bootstrap\ApplicationFactory;
use Library\Configuration\Configuration;
use Library\Configuration\Environment;
use Library\Configuration\Options\AppOptions;
use Library\Configuration\Options\ImportOptions;
use Library\Configuration\Options\LoggingOptions;
use Library\Tests\Support\TestConfiguration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Slim\Psr7\Factory\ServerRequestFactory;

/** Check the HTTP pipeline with isolated settings and no network or database access. */
final class ApplicationFactoryTest extends TestCase
{
    /** Slim must expose the same configuration instances used to build its container. */
    public function testSlimUsesTheConfiguredContainer(): void
    {
        $configuration = TestConfiguration::create();
        $app = ApplicationFactory::fromConfiguration($configuration);
        $container = $app->getContainer();

        self::assertNotNull($container);
        self::assertSame($configuration, $container->get(Configuration::class));
        self::assertSame($configuration->app, $container->get(AppOptions::class));
    }

    /** Public metadata must reflect this container's limits without exposing any other options. */
    public function testCapabilitiesUseConfiguredLimits(): void
    {
        $configuration = TestConfiguration::create(import: new ImportOptions(65536, 20));
        $app = ApplicationFactory::fromConfiguration($configuration);
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/capabilities');
        $response = $app->handle($request);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame([
            'import' => ['maxFileSizeBytes' => 65536, 'maxItems' => 20],
            'export' => ['enabled' => false],
        ], json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR));
    }

    /** Routing errors must reach the JSON error handler even for a browser request. */
    #[DataProvider('debugSettings')]
    public function testProblemsAreSafeRegardlessOfDebugSettings(Environment $environment, bool $debug): void
    {
        $defaults = TestConfiguration::create();
        $configuration = new Configuration(
            $environment,
            new AppOptions('Library', $debug, 'UTC', '0.1.0'),
            $defaults->database,
            $defaults->tokens,
            $defaults->swagger,
            new LoggingOptions('library', 'critical', 'stderr', 'json', dirname(__DIR__, 3)),
            $defaults->cors,
            $defaults->login,
            $defaults->import
        );
        $app = ApplicationFactory::fromConfiguration($configuration);
        $app->get('/failure', function (): never {
            throw new RuntimeException('synthetic private data', 404);
        });
        $requests = new ServerRequestFactory();
        $request = $requests->createServerRequest('GET', '/api/missing')
            ->withHeader('Accept', 'text/html');

        $this->assertProblem($app->handle($request), 404, 'Not Found', 'NOT_FOUND');
        $failure = $app->handle($requests->createServerRequest('GET', '/failure'));
        $this->assertProblem($failure, 500, 'Internal Server Error', 'INTERNAL_SERVER_ERROR');
    }

    public function testMethodNotAllowedPreservesAllowHeader(): void
    {
        $app = ApplicationFactory::fromConfiguration(TestConfiguration::create());
        $requests = new ServerRequestFactory();
        foreach (['POST', 'OPTIONS'] as $method) {
            $response = $app->handle($requests->createServerRequest($method, '/api/health'));
            $this->assertProblem($response, 405, 'Method Not Allowed', 'METHOD_NOT_ALLOWED');
            self::assertContains('GET', $response->getHeader('Allow'));
        }
    }

    private function assertProblem(ResponseInterface $response, int $status, string $title, string $code): void
    {
        self::assertSame($status, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
        $id = $response->getHeaderLine('X-Request-ID');
        self::assertNotEmpty($id);
        self::assertSame([
            'type' => 'about:blank',
            'title' => $title,
            'status' => $status,
            'code' => $code,
            'requestId' => $id,
        ], json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR));
    }

    public static function debugSettings(): iterable
    {
        yield 'production' => [Environment::Production, false];
        yield 'development with debug' => [Environment::Development, true];
        yield 'development without debug' => [Environment::Development, false];
    }
}
