<?php
declare(strict_types=1);

use Library\Auth\SessionService;
use Library\Bootstrap\ContainerFactory;
use Library\Tests\Support\IntegrationDatabase;
use Library\Tests\Support\TestConfiguration;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$container = ContainerFactory::create(TestConfiguration::create(database: IntegrationDatabase::options()));
$db = $container->get(PDO::class);
$db->exec('SET SESSION innodb_lock_wait_timeout = 10');
$service = $container->get(SessionService::class);
// Use stdin so the token never appears in the process list.
$token = stream_get_contents(STDIN);
echo $db->query('SELECT CONNECTION_ID()')->fetchColumn(), PHP_EOL;
echo $service->refresh($token) === null ? 'rejected' : 'rotated';
