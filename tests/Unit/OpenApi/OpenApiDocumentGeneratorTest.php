<?php
declare(strict_types=1);

namespace Library\Tests\Unit\OpenApi;

use Library\Bootstrap\ApplicationFactory;
use Library\Configuration\Options\AppOptions;
use Library\OpenApi\OpenApiDocumentGenerator;
use Library\Tests\Support\TestConfiguration;
use PHPUnit\Framework\TestCase;

/** Keep the generated contract aligned with metadata and registered API operations. */
final class OpenApiDocumentGeneratorTest extends TestCase
{
    /** A release changes the application version independently of the OpenAPI dialect. */
    public function testMetadataComesFromAppOptions(): void
    {
        $generator = new OpenApiDocumentGenerator(new AppOptions('Test Catalog', false, 'UTC', '2.4.1'));
        $document = json_decode($generator->generate(), true, flags: JSON_THROW_ON_ERROR);

        self::assertSame('3.1.0', $document['openapi']);
        self::assertSame('Test Catalog API', $document['info']['title']);
        self::assertSame('2.4.1', $document['info']['version']);
    }

    /** Compare both directions using a container with documentation routes disabled. */
    public function testDocumentedOperationsMatchSlimRoutes(): void
    {
        $configuration = TestConfiguration::create();
        $app = ApplicationFactory::fromConfiguration($configuration);
        $generator = new OpenApiDocumentGenerator($configuration->app);
        $document = json_decode($generator->generate(), true, flags: JSON_THROW_ON_ERROR);

        $registered = [];
        foreach ($app->getRouteCollector()->getRoutes() as $route) {
            foreach ($route->getMethods() as $method) {
                $registered[] = $method . ' ' . $route->getPattern();
            }
        }

        $documented = [];
        $methods = ['get', 'put', 'post', 'delete', 'options', 'head', 'patch', 'trace'];
        foreach ($document['paths'] as $path => $operations) {
            foreach (array_intersect($methods, array_keys($operations)) as $method) {
                $documented[] = strtoupper($method) . ' ' . $path;
            }
        }

        self::assertEqualsCanonicalizing($registered, $documented);
    }
}
