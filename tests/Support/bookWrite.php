<?php
declare(strict_types=1);

use Library\Bootstrap\ApplicationFactory;
use Library\Tests\Support\IntegrationDatabase;
use Library\Tests\Support\TestConfiguration;
use Slim\Psr7\Factory\ServerRequestFactory;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$app = ApplicationFactory::fromConfiguration(TestConfiguration::create(database: IntegrationDatabase::options()));
$db = $app->getContainer()->get(PDO::class);
$db->exec('SET SESSION innodb_lock_wait_timeout = 10');

// The parent observes this connection while the write waits for its row lock.
echo $db->query('SELECT CONNECTION_ID()')->fetchColumn(), PHP_EOL;
$request = (new ServerRequestFactory())->createServerRequest($_SERVER['argv'][1], '/api/books/' . $_SERVER['argv'][2])
    ->withHeader('Authorization', 'Bearer ' . trim(fgets(STDIN)));
if ($_SERVER['argv'][1] === 'PUT') {
    $request = $request->withHeader('Content-Type', 'application/json');
    $request->getBody()->write(stream_get_contents(STDIN));
}
$response = $app->handle($request);
$body = (string) $response->getBody();
echo json_encode([
    'status' => $response->getStatusCode(),
    'body' => $body === '' ? null : json_decode($body, true, flags: JSON_THROW_ON_ERROR),
], JSON_THROW_ON_ERROR);
