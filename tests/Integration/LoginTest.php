<?php
declare(strict_types=1);

namespace Library\Tests\Integration;

use Library\Auth\LoginAttemptRepository;
use Library\Auth\SessionService;
use Library\Bootstrap\ApplicationFactory;
use Library\Configuration\Options\AdminOptions;
use Library\Configuration\Options\CorsOptions;
use Library\Database\PdoFactory;
use Library\Tests\Support\IntegrationDatabase;
use Library\Tests\Support\TestConfiguration;
use Library\Users\AdminInitializer;
use Monolog\Handler\TestHandler;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use Slim\App;
use Slim\Psr7\Factory\ServerRequestFactory;

/** Exercise login, CSRF, cookie rotation and the shared limiter on a disposable database. */
final class LoginTest extends TestCase
{
    private App $app;
    private PDO $db;
    private string $body;

    /** Use a fresh secret with whitespace so accidental password trimming fails the test. */
    protected function setUp(): void
    {
        $cors = new CorsOptions(true, ['https://library.test'], ['POST'], ['Content-Type', 'X-CSRF-Protection'],
            ['X-Request-ID', 'Retry-After'], true, 600);
        $config = TestConfiguration::create(cors: $cors, database: IntegrationDatabase::options());
        $this->app = ApplicationFactory::fromConfiguration($config);
        $container = $this->app->getContainer();
        $this->db = $container->get(PDO::class);
        $password = ' ' . bin2hex(random_bytes(16)) . ' ';
        $container->get(AdminInitializer::class)->initialize(new AdminOptions('login-test', 'Test', 'Admin', $password));
        $this->body = json_encode(['username' => 'login-test', 'password' => $password], JSON_THROW_ON_ERROR);
    }

    /** Login commits its reservations and sessions independently of the test. */
    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->exec("DELETE FROM users WHERE username = 'login-test'");
            $this->db->exec('DELETE FROM login_attempts');
        }
    }

    /** Build the same request as the browser including transport-level peer information. */
    private function request(string $body, string $address = '192.0.2.1'): ServerRequestInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest('POST', '/api/auth/login', ['REMOTE_ADDR' => $address])
            ->withHeader('Origin', 'https://library.test')
            ->withHeader('X-CSRF-Protection', '1')
            ->withHeader('Content-Type', 'application/json; charset=utf-8');
        $request->getBody()->write($body);

        return $request;
    }

    /** Check safe errors without exposing response credentials in assertion messages. */
    private function error(ServerRequestInterface $request, int $status, string $code): ResponseInterface
    {
        $response = $this->app->handle($request);
        self::assertSame($status, $response->getStatusCode());
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertFalse($response->hasHeader('Set-Cookie'));
        self::assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
        $problem = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($code, $problem['code']);
        self::assertSame($response->getHeaderLine('X-Request-ID'), $problem['requestId']);

        return $response;
    }

    /** Verify real request and error log records without printing sensitive values on failure. */
    public function testLoginLogsExcludeCredentials(): void
    {
        $handler = new TestHandler();
        $this->app->getContainer()->get(LoggerInterface::class)->setHandlers([$handler]);
        $login = $this->app->handle($this->request($this->body));
        self::assertSame(200, $login->getStatusCode());
        $access = json_decode((string) $login->getBody(), true, flags: JSON_THROW_ON_ERROR)['accessToken'];
        self::assertSame(1, preg_match('/^library_refresh_token=([^;]+)/', $login->getHeaderLine('Set-Cookie'), $parts));
        $request = $this->request($this->body)
            ->withHeader('Cookie', 'library_refresh_token=' . $parts[1])
            ->withHeader('Authorization', 'Bearer ' . $access)
            ->withoutHeader('X-CSRF-Protection');
        $failure = $this->error($request, 403, 'CSRF_FAILED');

        $records = json_encode($handler->getRecords(), JSON_THROW_ON_ERROR);
        foreach ([$login, $failure] as $response) {
            $id = $response->getHeaderLine('X-Request-ID');
            self::assertTrue($id !== '' && str_contains($records, $id));
        }
        $password = json_decode($this->body, true, flags: JSON_THROW_ON_ERROR)['password'];
        foreach ([trim($password), $access, $parts[1], hash('sha256', $access), hash('sha256', $parts[1])] as $value) {
            self::assertFalse(str_contains($records, $value));
        }
    }

    /** One request removes at most 100 stale attempts and old rows never consume the current budget. */
    public function testBoundedCleanup(): void
    {
        $insert = $this->db->prepare(
            'INSERT INTO login_attempts (id, ip_address, attempted_at) VALUES (?, ?, UTC_TIMESTAMP(6) - INTERVAL 61 SECOND)'
        );
        for ($i = 0; $i < 101; ++$i) {
            $insert->execute([Uuid::uuid7()->toString(), inet_pton('192.0.2.1')]);
        }
        foreach ([1, 0] as $remaining) {
            self::assertSame(200, $this->app->handle($this->request($this->body))->getStatusCode());
            self::assertSame($remaining, $this->db->query('SELECT COUNT(*) FROM login_attempts')->fetchColumn());
        }
    }

    /** A successful login returns an access token only, and replaces the previous browser session. */
    public function testLoginAndReplacement(): void
    {
        $request = $this->request($this->body);
        $response = $this->app->handle($request);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        $data = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['accessToken', 'expiresIn'], array_keys($data));
        self::assertTrue($data['expiresIn'] > 0 && $data['expiresIn'] <= 900);
        $cookie = $response->getHeaderLine('Set-Cookie');
        self::assertTrue(preg_match('/^library_refresh_token=([a-f0-9]{64}); Path=\/api\/auth; Max-Age=(\d+); HttpOnly; SameSite=Lax; Secure$/D', $cookie, $parts) === 1);
        self::assertTrue((int) $parts[2] > 0 && (int) $parts[2] <= 28800);
        $sessions = $this->app->getContainer()->get(SessionService::class);
        self::assertNotNull($sessions->userIdForAccess($data['accessToken']));
        $cookies = ['library_refresh_token' => $parts[1]];
        $this->error($this->request('{"username":"login-test","password":"wrong"}')->withCookieParams($cookies), 401, 'LOGIN_FAILED');
        self::assertNotNull($sessions->userIdForAccess($data['accessToken']));
        $second = $this->app->handle($request->withCookieParams($cookies)
            ->withoutHeader('Origin')->withHeader('Referer', 'https://library.test/books?q=x'));
        self::assertSame(200, $second->getStatusCode());
        self::assertNull($sessions->userIdForAccess($data['accessToken']));
        self::assertSame(1, $this->db->query('SELECT COUNT(*) FROM login_attempts')->fetchColumn());
    }

    /** CSRF and invalid input must never consume the credential verification budget. */
    public function testRejectedRequests(): void
    {
        $request = $this->request($this->body);
        foreach ([
            $request->withoutHeader('X-CSRF-Protection'),
            $request->withoutHeader('Origin'),
            $request->withHeader('Origin', 'null')->withHeader('Referer', 'https://library.test/'),
            $request->withHeader('Origin', 'https://library.test.evil.test'),
            $request->withoutHeader('Origin')->withHeader('Referer', 'https://library.test@evil.test/'),
        ] as $invalid) {
            $this->error($invalid, 403, 'CSRF_FAILED');
        }
        $this->error($request->withHeader('Content-Type', 'text/plain'), 415, 'UNSUPPORTED_MEDIA_TYPE');
        $this->error($this->request('{'), 400, 'INVALID_JSON');
        $this->error($this->request('{"username":[],"password":null}'), 422, 'VALIDATION_FAILED');
        $this->error($this->request($this->body, ''), 503, 'SERVICE_UNAVAILABLE');
        self::assertSame(0, $this->db->query('SELECT COUNT(*) FROM login_attempts')->fetchColumn());
        self::assertSame(0, $this->db->query('SELECT COUNT(*) FROM auth_sessions')->fetchColumn());
    }

    /** A shared peer budget survives application recreation, ignores proxy claims and expires. */
    public function testSlidingWindow(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $name = $i === 0 ? 'unknown' : 'login-test';
            $this->error($this->request(json_encode(['username' => $name, 'password' => 'wrong'], JSON_THROW_ON_ERROR))
                ->withHeader('X-Forwarded-For', '192.0.2.' . ($i + 2)), 401, 'LOGIN_FAILED');
        }
        $response = $this->error($this->request($this->body, '::ffff:192.0.2.1'), 429, 'RATE_LIMITED');
        $delay = (int) $response->getHeaderLine('Retry-After');
        self::assertTrue($delay > 0 && $delay <= 60);
        self::assertSame('X-Request-ID, Retry-After', $response->getHeaderLine('Access-Control-Expose-Headers'));
        $this->app = ApplicationFactory::fromConfiguration(TestConfiguration::create(database: IntegrationDatabase::options()));
        $this->error($this->request($this->body), 429, 'RATE_LIMITED');
        self::assertSame(200, $this->app->handle($this->request($this->body, '2001:db8::1'))->getStatusCode());
        self::assertSame(5, $this->db->query('SELECT COUNT(*) FROM login_attempts')->fetchColumn());
        $this->db->exec('UPDATE login_attempts SET attempted_at = UTC_TIMESTAMP(6) - INTERVAL 61 SECOND');
        self::assertSame(200, $this->app->handle($this->request($this->body))->getStatusCode());
        self::assertSame(0, $this->db->query('SELECT COUNT(*) FROM login_attempts')->fetchColumn());
    }

    /** Release six separate connections together and ensure only five reach password verification. */
    public function testConcurrentLoginLimit(): void
    {
        $workers = [];
        for ($i = 0; $i < 6; $i++) {
            $process = proc_open([PHP_BINARY, __DIR__ . '/../Support/loginAttempt.php'],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes);
            self::assertIsResource($process);
            $workers[] = [$process, $pipes];
        }
        foreach ($workers as [, $pipes]) {
            self::assertSame("ready\n", fgets($pipes[1]));
        }
        foreach ($workers as [, $pipes]) {
            fclose($pipes[0]);
        }
        foreach ($workers as [$process, $pipes]) {
            $statuses[] = (int) stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            self::assertSame(0, proc_close($process));
        }
        self::assertEqualsCanonicalizing([401, 401, 401, 401, 401, 429], $statuses);
        self::assertSame(5, $this->db->query('SELECT COUNT(*) FROM login_attempts')->fetchColumn());
    }

    /** A failed session insert must leave the rate-limit reservation intact. */
    public function testSessionFailureKeepsReservation(): void
    {
        $container = $this->app->getContainer();
        $id = $container->get(LoginAttemptRepository::class)->reserve('192.0.2.1');
        try {
            $container->get(SessionService::class)->start(Uuid::uuid7()->toString(), reservation: $id);
            self::fail('Expected the user foreign key to reject the session.');
        } catch (PDOException $error) {
            self::assertSame(1452, $error->errorInfo[1]);
        }
        self::assertSame(1, $this->db->query('SELECT COUNT(*) FROM login_attempts')->fetchColumn());
    }

    /** A busy database lock must fail closed instead of bypassing the budget. */
    public function testLockTimeout(): void
    {
        $other = PdoFactory::create(IntegrationDatabase::options());
        $lock = "SHA2(CONCAT(DATABASE(), '.login.', HEX(INET6_ATON('192.0.2.1'))), 256)";
        self::assertSame(1, $other->query("SELECT GET_LOCK($lock, 0)")->fetchColumn());
        try {
            $this->error($this->request($this->body), 503, 'SERVICE_UNAVAILABLE');
            self::assertSame(0, $this->db->query('SELECT COUNT(*) FROM auth_sessions')->fetchColumn());
        } finally {
            $other->query("SELECT RELEASE_LOCK($lock)");
        }
    }
}
