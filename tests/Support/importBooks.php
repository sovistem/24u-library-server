<?php
declare(strict_types=1);

use Library\Bootstrap\ApplicationFactory;
use Library\Tests\Support\IntegrationDatabase;
use Library\Tests\Support\TestConfiguration;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\UploadedFile;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

/** Pause before the last insert while the first two unique keys are still locked. */
final class SynchronizedImportStatement extends PDOStatement
{
    /** Keep native execution and let InnoDB decide which transaction wins. */
    public function execute(?array $params = null): bool
    {
        static $inserts = 0;
        if (str_starts_with($this->queryString, 'INSERT INTO books') && ++$inserts === 3) {
            echo "ready\n";
            if (fgets(STDIN) !== "go\n") {
                throw new RuntimeException('Parent closed the synchronization pipe.');
            }
        }

        return parent::execute($params);
    }
}

$app = ApplicationFactory::fromConfiguration(TestConfiguration::create(database: IntegrationDatabase::options()));
$db = $app->getContainer()->get(PDO::class);
$db->setAttribute(PDO::ATTR_STATEMENT_CLASS, [SynchronizedImportStatement::class]);
$db->exec('SET SESSION innodb_lock_wait_timeout = 10');

// Read the token through a private pipe, never through process arguments.
$access = trim(fgets(STDIN));
$json = fgets(STDIN);
$request = (new ServerRequestFactory())->createServerRequest('POST', '/api/books/import')
    ->withHeader('Authorization', 'Bearer ' . $access)
    ->withHeader('Content-Type', 'multipart/form-data; boundary=test')
    ->withUploadedFiles(['file' => new UploadedFile((new StreamFactory())->createStream($json))]);
$response = $app->handle($request);
echo json_encode([
    'status' => $response->getStatusCode(),
    'body' => json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR),
    'inTransaction' => $db->inTransaction(),
], JSON_THROW_ON_ERROR), PHP_EOL;
