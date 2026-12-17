<?php
declare(strict_types=1);

use Library\Bootstrap\ApplicationFactory;
use Library\Tests\Support\IntegrationDatabase;
use Library\Tests\Support\TestConfiguration;
use Slim\Psr7\Factory\ServerRequestFactory;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$app = ApplicationFactory::fromConfiguration(TestConfiguration::create(database: IntegrationDatabase::options()));
$app->getContainer()->get(PDO::class);
$request = (new ServerRequestFactory())->createServerRequest('POST', '/api/auth/login', ['REMOTE_ADDR' => '192.0.2.1'])
    ->withHeader('Content-Type', 'application/json')
    ->withHeader('Origin', 'https://library.test')
    ->withHeader('X-CSRF-Protection', '1');
$request->getBody()->write('{"username":"login-test","password":"wrong"}');
echo "ready\n";
fgets(STDIN);
echo $app->handle($request)->getStatusCode();
