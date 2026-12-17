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
        $generator = new OpenApiDocumentGenerator(new AppOptions('Test Catalog', false, 'UTC', '2.4.1'), TestConfiguration::create()->login);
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
        $generator = new OpenApiDocumentGenerator($configuration->app, $configuration->login);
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

    /** The homepage can rely on a non-negative integer without authenticating. */
    public function testStatisticsContract(): void
    {
        $config = TestConfiguration::create();
        $generator = new OpenApiDocumentGenerator($config->app, $config->login);
        $document = json_decode($generator->generate(), true, flags: JSON_THROW_ON_ERROR);
        $operation = $document['paths']['/api/statistics']['get'];
        self::assertArrayNotHasKey('security', $operation);
        $schema = $operation['responses'][200]['content']['application/json']['schema'];
        self::assertSame(['totalBooks'], $schema['required']);
        self::assertSame('integer', $schema['properties']['totalBooks']['type']);
        self::assertSame(0, $schema['properties']['totalBooks']['minimum']);
    }

    /** The frontend can discover both limits and export availability before login. */
    public function testCapabilitiesContract(): void
    {
        $config = TestConfiguration::create();
        $generator = new OpenApiDocumentGenerator($config->app, $config->login);
        $document = json_decode($generator->generate(), true, flags: JSON_THROW_ON_ERROR);
        $operation = $document['paths']['/api/capabilities']['get'];
        self::assertArrayNotHasKey('security', $operation);
        $schema = $operation['responses'][200]['content']['application/json']['schema'];
        self::assertEqualsCanonicalizing(['import', 'export'], $schema['required']);
        $import = $schema['properties']['import'];
        self::assertEqualsCanonicalizing(['maxFileSizeBytes', 'maxItems'], $import['required']);
        self::assertSame(5242880, $import['properties']['maxFileSizeBytes']['maximum']);
        self::assertSame(1000, $import['properties']['maxItems']['maximum']);
        self::assertSame('boolean', $schema['properties']['export']['properties']['enabled']['type']);
    }

    /** Detail must reference the shared list fields and require its additional keys even when annotation is null. */
    public function testBookDetailSchema(): void
    {
        $configuration = TestConfiguration::create();
        $generator = new OpenApiDocumentGenerator($configuration->app, $configuration->login);
        $document = json_decode($generator->generate(), true, flags: JSON_THROW_ON_ERROR);
        $operation = $document['paths']['/api/books/{id}']['get'];
        self::assertSame('#/components/schemas/BookDetail',
            $operation['responses'][200]['content']['application/json']['schema']['$ref']);
        $schemas = $document['components']['schemas']['BookDetail']['allOf'];

        self::assertArrayHasKey('BookListItem', $document['components']['schemas']);
        self::assertSame('#/components/schemas/BookListItem', $schemas[0]['$ref']);
        self::assertEqualsCanonicalizing(['annotation', 'createdAt', 'updatedAt'], $schemas[1]['required']);
        self::assertEqualsCanonicalizing(['string', 'null'], $schemas[1]['properties']['annotation']['type']);
        self::assertArrayHasKey(404, $operation['responses']);
    }

    /** Creation requires Bearer authentication and returns the same resource as the public detail. */
    public function testCreateBookContract(): void
    {
        $configuration = TestConfiguration::create();
        $generator = new OpenApiDocumentGenerator($configuration->app, $configuration->login);
        $document = json_decode($generator->generate(), true, flags: JSON_THROW_ON_ERROR);
        $operation = $document['paths']['/api/books']['post'];
        self::assertSame([['bearerAuth' => []]], $operation['security']);
        self::assertSame('#/components/schemas/BookWrite',
            $operation['requestBody']['content']['application/json']['schema']['$ref']);
        $schema = $document['components']['schemas']['BookWrite'];
        self::assertFalse($schema['additionalProperties']);
        self::assertSame(0.5, $schema['properties']['rating']['multipleOf']);
        self::assertEqualsCanonicalizing([201, 400, 401, 409, 415, 422], array_keys($operation['responses']));
        $created = $operation['responses'][201];
        self::assertTrue($created['headers']['Location']['required']);
        self::assertSame('#/components/schemas/BookDetail', $created['content']['application/json']['schema']['$ref']);
    }

    /** PUT must share the write contract while GET on the same path remains public. */
    public function testUpdateBookContract(): void
    {
        $config = TestConfiguration::create();
        $generator = new OpenApiDocumentGenerator($config->app, $config->login);
        $document = json_decode($generator->generate(), true, flags: JSON_THROW_ON_ERROR);
        $path = $document['paths']['/api/books/{id}'];
        self::assertArrayNotHasKey('security', $path['get']);
        $operation = $path['put'];
        self::assertSame([['bearerAuth' => []]], $operation['security']);
        self::assertSame('id', $operation['parameters'][0]['name']);
        self::assertTrue($operation['requestBody']['required']);
        self::assertSame('#/components/schemas/BookWrite',
            $operation['requestBody']['content']['application/json']['schema']['$ref']);
        self::assertSame('#/components/schemas/BookDetail',
            $operation['responses'][200]['content']['application/json']['schema']['$ref']);
        self::assertEqualsCanonicalizing([200, 400, 401, 404, 409, 415, 422], array_keys($operation['responses']));
    }

    /** The protected delete takes only the path ID and returns no representation on success. */
    public function testDeleteBookContract(): void
    {
        $config = TestConfiguration::create();
        $generator = new OpenApiDocumentGenerator($config->app, $config->login);
        $document = json_decode($generator->generate(), true, flags: JSON_THROW_ON_ERROR);
        $operation = $document['paths']['/api/books/{id}']['delete'];
        self::assertSame([['bearerAuth' => []]], $operation['security']);
        self::assertSame('id', $operation['parameters'][0]['name']);
        self::assertTrue($operation['parameters'][0]['required']);
        self::assertArrayNotHasKey('requestBody', $operation);
        self::assertEqualsCanonicalizing([204, 401, 404], array_keys($operation['responses']));
        self::assertArrayNotHasKey('content', $operation['responses'][204]);
    }

    /** Swagger must offer a single file picker and document all batch outcomes. */
    public function testImportBooksContract(): void
    {
        $config = TestConfiguration::create();
        $generator = new OpenApiDocumentGenerator($config->app, $config->login);
        $document = json_decode($generator->generate(), true, flags: JSON_THROW_ON_ERROR);
        $operation = $document['paths']['/api/books/import']['post'];
        self::assertSame([['bearerAuth' => []]], $operation['security']);
        $upload = $operation['requestBody']['content']['multipart/form-data']['schema'];
        self::assertSame(['file'], $upload['required']);
        self::assertSame('binary', $upload['properties']['file']['format']);
        self::assertEqualsCanonicalizing([200, 400, 401, 413, 415, 422, 500, 503], array_keys($operation['responses']));
        $summary = $operation['responses'][200]['content']['application/json']['schema'];
        self::assertEqualsCanonicalizing(
            ['totalItems', 'importedItems', 'duplicateItems', 'invalidItems', 'errors'], $summary['required']
        );
    }

    /** Keep print filters and list items aligned without advertising pagination. */
    public function testPrintContract(): void
    {
        $configuration = TestConfiguration::create();
        $generator = new OpenApiDocumentGenerator($configuration->app, $configuration->login);
        $document = json_decode($generator->generate(), true, flags: JSON_THROW_ON_ERROR);
        $list = $document['paths']['/api/books']['get'];
        $print = $document['paths']['/api/books/print']['get'];
        $parameters = array_column($list['parameters'], null, 'name');
        unset($parameters['page'], $parameters['pageSize']);
        self::assertEquals($parameters, array_column($print['parameters'], null, 'name'));

        $schema = $print['responses'][200]['content']['application/json']['schema'];
        self::assertSame(['items'], array_keys($schema['properties']));
        self::assertSame('#/components/schemas/BookListItem', $schema['properties']['items']['items']['$ref']);
        self::assertArrayHasKey(422, $print['responses']);
    }

    /** Swagger must send opaque Bearer credentials only to protected operations. */
    public function testCurrentUserSecurity(): void
    {
        $configuration = TestConfiguration::create();
        $generator = new OpenApiDocumentGenerator($configuration->app, $configuration->login);
        $document = json_decode($generator->generate(), true, flags: JSON_THROW_ON_ERROR);
        $operation = $document['paths']['/api/auth/me']['get'];
        self::assertSame('bearer', $document['components']['securitySchemes']['bearerAuth']['scheme']);
        self::assertSame([['bearerAuth' => []]], $operation['security']);
        self::assertArrayHasKey(401, $operation['responses']);
        self::assertArrayNotHasKey('security', $document['paths']['/api/auth/login']['post']);
        self::assertArrayNotHasKey('security', $document['paths']['/api/books']['get']);
    }

    /** Both operations issue the same JSON, while refresh authenticates exclusively by cookie. */
    public function testRefreshContract(): void
    {
        $configuration = TestConfiguration::create();
        $generator = new OpenApiDocumentGenerator($configuration->app, $configuration->login);
        $document = json_decode($generator->generate(), true, flags: JSON_THROW_ON_ERROR);
        $cookie = $document['components']['securitySchemes']['refreshCookie'];
        self::assertSame('cookie', $cookie['in']);
        self::assertSame($configuration->login->refreshTokenName, $cookie['name']);
        $operation = $document['paths']['/api/auth/refresh']['post'];
        self::assertSame([['refreshCookie' => []]], $operation['security']);
        self::assertSame('X-CSRF-Protection', $operation['parameters'][0]['name']);
        self::assertArrayNotHasKey('requestBody', $operation);
        foreach (['login', 'refresh'] as $name) {
            $response = $document['paths']['/api/auth/' . $name]['post']['responses'][200];
            self::assertSame('#/components/schemas/TokenResponse', $response['content']['application/json']['schema']['$ref']);
        }
        self::assertSame(['accessToken', 'expiresIn'], $document['components']['schemas']['TokenResponse']['required']);
    }

    /** Logout requires CSRF even when there are no credentials left to revoke. */
    public function testLogoutContract(): void
    {
        $configuration = TestConfiguration::create();
        $generator = new OpenApiDocumentGenerator($configuration->app, $configuration->login);
        $document = json_decode($generator->generate(), true, flags: JSON_THROW_ON_ERROR);
        $operation = $document['paths']['/api/auth/logout']['post'];
        self::assertSame([['refreshCookie' => []], ['bearerAuth' => []], []], $operation['security']);
        self::assertSame('X-CSRF-Protection', $operation['parameters'][0]['name']);
        self::assertTrue($operation['parameters'][0]['required']);
        self::assertArrayNotHasKey('content', $operation['responses'][204]);
        self::assertArrayHasKey(403, $operation['responses']);
        self::assertArrayHasKey(409, $operation['responses']);
    }
}
