<?php
declare(strict_types=1);

namespace Library\Tests\Unit\Logging;

use Library\Bootstrap\ApplicationFactory;
use Library\Configuration\Options\LoggingOptions;
use Library\Logging\LoggerFactory;
use Library\Tests\Support\TestConfiguration;
use Monolog\Formatter\JsonFormatter;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\StreamHandler;
use Monolog\Logger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Slim\Psr7\Factory\ServerRequestFactory;

/** Verify real Monolog output using only synthetic failures and private temporary files. */
final class LoggerFactoryTest extends TestCase
{
    private string $root;

    /** Isolate daily rotation from application logs and other test runs. */
    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/library-log-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/var/log', 0700, true);
    }

    /** Delete only files created under this test's temporary log directory. */
    protected function tearDown(): void
    {
        foreach (glob($this->root . '/var/log/*.log') as $file) {
            unlink($file);
        }
        rmdir($this->root . '/var/log');
        rmdir($this->root . '/var');
        rmdir($this->root);
    }

    /** Both formats support standard error without creating a local log file. */
    #[DataProvider('formats')]
    public function testStandardErrorUsesSelectedFormatter(string $format, string $formatter): void
    {
        $options = new LoggingOptions('library', 'info', 'stderr', $format, $this->root);
        $logger = LoggerFactory::create($options);

        self::assertInstanceOf(Logger::class, $logger);
        $handler = $logger->getHandlers()[0];
        if (!$handler instanceof StreamHandler) {
            self::fail('Expected a stream handler.');
        }
        self::assertSame('php://stderr', $handler->getUrl());
        self::assertInstanceOf($formatter, $handler->getFormatter());
    }

    /** Map configuration names to the expected Monolog formatters. */
    public static function formats(): iterable
    {
        yield 'structured' => ['json', JsonFormatter::class];
        yield 'local' => ['text', LineFormatter::class];
    }

    /** The threshold is inclusive and rotation removes only older matching files. */
    public function testTextOutputRespectsLevelAndRetention(): void
    {
        $old = $this->root . '/var/log/test-2000-01-01.log';
        touch($old);
        $options = new LoggingOptions('library', 'info', 'file', 'text', $this->root, 'var/log/test.log', 1);
        $logger = LoggerFactory::create($options);
        $logger->debug('Below threshold');
        $logger->info('Import finished', ['count' => 3]);

        self::assertFileDoesNotExist($old);
        $files = glob($this->root . '/var/log/test-*.log');
        self::assertCount(1, $files);
        $lines = file($files[0]);
        self::assertCount(1, $lines);
        self::assertStringContainsString('library.INFO: Import finished', $lines[0]);
        self::assertStringContainsString('"count":3', $lines[0]);
    }

    /** Slim must log only safe diagnostic fields, even when input and the exception contain secrets. */
    public function testHttpFailuresProduceSafeStructuredRecords(): void
    {
        $options = new LoggingOptions('library', 'info', 'file', 'json', $this->root, 'var/log/test.log', 2);
        $app = ApplicationFactory::fromConfiguration(TestConfiguration::create(logging: $options));
        $container = $app->getContainer();
        self::assertSame($container->get(LoggerInterface::class), $container->get(LoggerInterface::class));

        $app->post('/failure', function (): never {
            throw new RuntimeException('synthetic exception details');
        });
        $requests = new ServerRequestFactory();
        $request = $requests->createServerRequest('POST', '/failure?input=synthetic')
            ->withHeader('X-Request-ID', 'synthetic')
            ->withHeader('Authorization', 'Bearer synthetic')
            ->withHeader('Cookie', 'session=synthetic');
        $request->getBody()->write('synthetic body');

        $clientId = \Ramsey\Uuid\Uuid::uuid7()->toString();
        $responses = [
            200 => $app->handle($requests->createServerRequest('GET', '/api/health')
                ->withHeader('X-Request-ID', $clientId)),
            404 => $app->handle($requests->createServerRequest('GET', '/missing')),
            500 => $app->handle($request),
        ];
        $ids = [];
        foreach ($responses as $status => $response) {
            self::assertSame($status, $response->getStatusCode());
            $ids[$status] = $response->getHeaderLine('X-Request-ID');
            self::assertTrue(\Ramsey\Uuid\Uuid::isValid($ids[$status]));
        }
        self::assertNotSame($clientId, $ids[200]);
        self::assertCount(3, array_unique($ids));

        $files = glob($this->root . '/var/log/test-*.log');
        self::assertCount(1, $files);
        $lines = file($files[0]);
        self::assertCount(5, $lines);
        self::assertStringNotContainsString($clientId, implode('', $lines));
        self::assertStringNotContainsString('synthetic', implode('', $lines));

        $completed = [];
        $errors = [];
        foreach ($lines as $line) {
            $record = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            $context = $record['context'];
            $status = $context['statusCode'];
            self::assertSame($ids[$status], $context['requestId']);
            self::assertSame('library', $record['channel']);
            self::assertStringEndsWith('+00:00', $record['datetime']);
            if ($record['level_name'] === 'INFO') {
                self::assertGreaterThanOrEqual(0, $context['durationMs']);
                $completed[] = $status;
            } else {
                $errors[$status] = $record['level_name'];
                self::assertArrayHasKey('exceptionType', $context);
                if ($status === 500) {
                    self::assertSame(RuntimeException::class, $context['exceptionType']);
                }
            }
        }
        self::assertSame([200, 404, 500], $completed);
        self::assertSame([404 => 'NOTICE', 500 => 'ERROR'], $errors);
    }

    public function testOptionalFieldsAndCompletionLoggingCanBeDisabled(): void
    {
        foreach ([true, false] as $enabled) {
            $options = new LoggingOptions(
                'library', 'info', 'file', 'json', $this->root, 'var/log/test.log', 2,
                requestEnabled: $enabled, includeDuration: false, includeRequestId: false
            );
            $app = ApplicationFactory::fromConfiguration(TestConfiguration::create(logging: $options));
            $response = $app->handle((new ServerRequestFactory())->createServerRequest('GET', '/missing'));
            self::assertTrue($response->hasHeader('X-Request-ID'));
        }

        $lines = file(glob($this->root . '/var/log/test-*.log')[0]);
        self::assertCount(3, $lines);
        foreach ($lines as $line) {
            $context = json_decode($line, true, flags: JSON_THROW_ON_ERROR)['context'];
            self::assertArrayNotHasKey('durationMs', $context);
            self::assertArrayNotHasKey('requestId', $context);
        }
    }
}
