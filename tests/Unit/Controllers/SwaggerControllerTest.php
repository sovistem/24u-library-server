<?php
declare(strict_types=1);

namespace Library\Tests\Unit\Controllers;

use Library\Bootstrap\ApplicationFactory;
use Library\Tests\Support\TestConfiguration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;

/** Exercise the Swagger routes through the same Slim middleware as normal API requests. */
final class SwaggerControllerTest extends TestCase
{
    /** Every documentation resource must disappear when the feature is disabled. */
    public function testDisabledDocumentationReturnsNotFound(): void
    {
        $app = ApplicationFactory::fromConfiguration(TestConfiguration::create());
        $requests = new ServerRequestFactory();
        foreach ([
            '/api/swagger',
            '/api/openapi.json',
            '/api/swagger/assets/swagger-ui.css',
            '/api/swagger/assets/swagger-ui-bundle.js',
        ] as $path) {
            $response = $app->handle($requests->createServerRequest('GET', $path));
            self::assertSame(404, $response->getStatusCode(), $path);
        }
    }

    /** The browser should load local resources and avoid external validation or stored authorization. */
    public function testUiReferencesLocalAssetsAndDocument(): void
    {
        $app = ApplicationFactory::fromConfiguration(TestConfiguration::create(swaggerEnabled: true));
        $response = $app->handle((new ServerRequestFactory())->createServerRequest('GET', '/api/swagger'));
        $html = (string) $response->getBody();

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/html; charset=utf-8', $response->getHeaderLine('Content-Type'));
        self::assertStringContainsString('/api/swagger/assets/swagger-ui.css', $html);
        self::assertStringContainsString('/api/swagger/assets/swagger-ui-bundle.js', $html);
        self::assertStringContainsString('/api/openapi.json', $html);
        self::assertStringContainsString("validatorUrl: 'none'", $html);
        self::assertStringContainsString('persistAuthorization: false', $html);
        self::assertStringNotContainsString('://', $html);
    }

    /** The two bundled assets must be served with the correct MIME types. */
    #[DataProvider('assets')]
    public function testAssetIsAvailable(string $file, string $mime): void
    {
        $app = ApplicationFactory::fromConfiguration(TestConfiguration::create(swaggerEnabled: true));
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/swagger/assets/' . $file);
        $response = $app->handle($request);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame($mime, $response->getHeaderLine('Content-Type'));
        self::assertGreaterThan(0, $response->getBody()->getSize());
    }

    /** Only the files referenced by the UI are part of the asset contract. */
    public static function assets(): iterable
    {
        yield 'styles' => ['swagger-ui.css', 'text/css'];
        yield 'scripts' => ['swagger-ui-bundle.js', 'text/javascript'];
    }

    /** Other files from the installed package must remain private even when the UI is enabled. */
    public function testUnlistedPackageFileIsUnavailable(): void
    {
        $app = ApplicationFactory::fromConfiguration(TestConfiguration::create(swaggerEnabled: true));
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/api/swagger/assets/index.html');

        self::assertSame(404, $app->handle($request)->getStatusCode());
    }

    /** Compare the documented success schema with the actual response returned by Slim. */
    public function testHealthResponseMatchesDocumentedContract(): void
    {
        $app = ApplicationFactory::fromConfiguration(TestConfiguration::create(swaggerEnabled: true));
        $requests = new ServerRequestFactory();
        $response = $app->handle($requests->createServerRequest('GET', '/api/openapi.json'));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        $document = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $operation = $document['paths']['/api/health']['get'];
        self::assertSame('getHealth', $operation['operationId']);

        $health = $app->handle($requests->createServerRequest('GET', '/api/health'));
        $payload = json_decode((string) $health->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $content = $operation['responses'][$health->getStatusCode()]['content'];
        $schema = $content[$health->getHeaderLine('Content-Type')]['schema'];

        self::assertSame('object', $schema['type']);
        self::assertSame(['status'], $schema['required']);
        self::assertSame('string', $schema['properties']['status']['type']);
        self::assertSame([$payload['status']], $schema['properties']['status']['enum']);
        self::assertSame($payload['status'], $schema['properties']['status']['example']);
    }
}
