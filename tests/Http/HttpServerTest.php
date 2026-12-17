<?php
declare(strict_types=1);

namespace Library\Tests\Http;

use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;

/** Exercise the actual entry point and HTTP response emitter on a private loopback port. */
final class HttpServerTest extends TestCase
{
    private string $root;
    private string $url;

    /** @var resource|null */
    private $server = null;

    /** @var resource|null Keep stderr open until the server exits. */
    private $stderr = null;

    protected function setUp(): void
    {
        $project = dirname(__DIR__, 2);
        $this->root = sys_get_temp_dir() . '/library-http-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/public', 0700, true);
        copy($project . '/public/index.php', $this->root . '/public/index.php');
        symlink($project . '/config', $this->root . '/config');
        symlink($project . '/vendor', $this->root . '/vendor');
    }

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        if (is_resource($this->stderr)) {
            fclose($this->stderr);
        }
        unlink($this->root . '/vendor');
        unlink($this->root . '/config');
        unlink($this->root . '/public/index.php');
        rmdir($this->root . '/public');
        rmdir($this->root);
    }

    private function start(string $environment): void
    {
        // Port zero lets the OS allocate a free port without a check-then-bind race.
        $this->server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:0', '-t', 'public', 'public/index.php'],
            [2 => ['pipe', 'w']],
            $pipes,
            $this->root,
            [
                'APP_ENV' => $environment,
                'DB_NAME' => 'library_test',
                'DB_USERNAME' => 'test_user',
                'DB_PASSWORD' => 'synthetic',
            ]
        );
        self::assertIsResource($this->server);
        $this->stderr = $pipes[2];
        stream_set_timeout($this->stderr, 5);
        $startup = (string) fgets($this->stderr);
        self::assertSame(1, preg_match('~http://127\.0\.0\.1:\d+~', $startup, $match), $startup);
        $this->url = $match[0];
    }

    /** @return array{array<string, string>, string} */
    private function request(string $method, string $path, int $status, array $headers = []): array
    {
        $context = stream_context_create(['http' => [
            'method' => $method,
            'header' => $headers,
            'timeout' => 5,
            'ignore_errors' => true,
            'follow_location' => false,
        ]]);
        $body = file_get_contents($this->url . $path, false, $context);
        self::assertIsString($body);
        $lines = http_get_last_response_headers();
        self::assertNotNull($lines);
        self::assertSame((string) $status, explode(' ', array_shift($lines))[1]);
        $fields = [];
        foreach ($lines as $line) {
            [$name, $value] = explode(':', $line, 2);
            $fields[strtolower($name)] = trim($value);
        }

        return [$fields, $body];
    }

    public function testDevelopmentCorsHealthAndProblemDetails(): void
    {
        $this->start('development');
        $origin = 'http://localhost:10000';
        $headers = ["Origin: $origin", 'X-Request-ID: client'];
        [$preflight, $empty] = $this->request('OPTIONS', '/api/health', 204, [
            ...$headers,
            'Access-Control-Request-Method: GET',
            'Access-Control-Request-Headers: authorization, content-type, x-csrf-protection',
        ]);
        self::assertSame('', $empty);
        self::assertSame($origin, $preflight['access-control-allow-origin']);
        self::assertSame('true', $preflight['access-control-allow-credentials']);

        [$health, $body] = $this->request('GET', '/api/health', 200, $headers);
        self::assertSame(['status' => 'ok'], json_decode($body, true, flags: JSON_THROW_ON_ERROR));
        self::assertSame('application/json', $health['content-type']);
        self::assertSame('X-Request-ID, Retry-After, Location', $health['access-control-expose-headers']);
        self::assertTrue(Uuid::isValid($health['x-request-id']));

        [$error, $body] = $this->request('POST', '/api/health', 405, $headers);
        self::assertSame('GET', $error['allow']);
        self::assertSame($origin, $error['access-control-allow-origin']);
        self::assertSame('application/problem+json', $error['content-type']);
        self::assertNotSame($health['x-request-id'], $error['x-request-id']);
        self::assertSame($error['x-request-id'], json_decode($body, true, flags: JSON_THROW_ON_ERROR)['requestId']);
    }

    /** Browsers must be able to request permission for an authenticated DELETE without a token. */
    public function testDeleteBookPreflight(): void
    {
        $this->start('development');
        $origin = 'http://localhost:10000';
        [$headers, $body] = $this->request('OPTIONS', '/api/books/' . Uuid::uuid7()->toString(), 204, [
            "Origin: $origin",
            'Access-Control-Request-Method: DELETE',
            'Access-Control-Request-Headers: authorization',
        ]);
        self::assertSame('', $body);
        self::assertSame($origin, $headers['access-control-allow-origin']);
        self::assertContains('DELETE', explode(', ', $headers['access-control-allow-methods']));
        self::assertContains('Authorization', explode(', ', $headers['access-control-allow-headers']));
    }

    public function testDevelopmentServesDocumentationAndAssets(): void
    {
        $this->start('development');
        [, $json] = $this->request('GET', '/api/openapi.json', 200);
        $document = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('getHealth', $document['paths']['/api/health']['get']['operationId']);
        foreach ([
            '/api/swagger' => 'text/html',
            '/api/swagger/assets/swagger-ui.css' => 'text/css',
            '/api/swagger/assets/swagger-ui-bundle.js' => 'text/javascript',
        ] as $path => $type) {
            [$headers, $body] = $this->request('GET', $path, 200);
            self::assertStringStartsWith($type, $headers['content-type']);
            self::assertNotEmpty($body);
        }
    }

    public function testProductionDisablesCorsAndDocumentation(): void
    {
        $this->start('production');
        [$health] = $this->request('GET', '/api/health', 200, ['Origin: http://localhost:10000']);
        self::assertArrayNotHasKey('access-control-allow-origin', $health);
        self::assertTrue(Uuid::isValid($health['x-request-id']));
        foreach (['/api/swagger', '/api/openapi.json'] as $path) {
            [$headers, $body] = $this->request('GET', $path, 404, ['Origin: http://localhost:10000']);
            self::assertArrayNotHasKey('access-control-allow-origin', $headers);
            self::assertSame('application/problem+json', $headers['content-type']);
            self::assertSame($headers['x-request-id'], json_decode($body, true, flags: JSON_THROW_ON_ERROR)['requestId']);
        }
    }

    public function testBootstrapFailureReturnsOnlyPublicFields(): void
    {
        $this->start('invalid');
        [$headers, $body] = $this->request('GET', '/api/health', 500);
        self::assertSame('application/problem+json', $headers['content-type']);
        self::assertArrayNotHasKey('x-request-id', $headers);
        self::assertSame('no-store', $headers['cache-control'] ?? null);
        self::assertSame([
            'type' => 'about:blank',
            'title' => 'Internal Server Error',
            'status' => 500,
            'code' => 'INTERNAL_SERVER_ERROR',
        ], json_decode($body, true, flags: JSON_THROW_ON_ERROR));
    }

    /** The browser preflight and CSRF rejection must both work before PDO connects. */
    public function testAuthPreflightAndMissingCsrf(): void
    {
        $this->start('development');
        $origin = 'http://localhost:10000';
        foreach (['login', 'refresh', 'logout', 'me'] as $endpoint) {
            $method = $endpoint === 'me' ? 'GET' : 'POST';
            $headers = $endpoint === 'me' ? 'authorization' : 'content-type, x-csrf-protection';
            foreach ([$origin, 'https://other.test'] as $source) {
                [$preflight] = $this->request('OPTIONS', "/api/auth/$endpoint", 204, [
                    "Origin: $source",
                    "Access-Control-Request-Method: $method",
                    "Access-Control-Request-Headers: $headers",
                ]);
                self::assertSame('no-store', $preflight['cache-control'] ?? null);
                self::assertSame($source === $origin ? $origin : null, $preflight['access-control-allow-origin'] ?? null);
                self::assertArrayNotHasKey('set-cookie', $preflight);
            }
        }
        [$response, $body] = $this->request('POST', '/api/auth/login', 403, ["Origin: $origin"]);
        self::assertSame($origin, $response['access-control-allow-origin']);
        self::assertSame('no-store', $response['cache-control']);
        self::assertSame('CSRF_FAILED', json_decode($body, true, flags: JSON_THROW_ON_ERROR)['code']);
    }
}
