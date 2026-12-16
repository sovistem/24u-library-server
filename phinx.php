<?php
declare(strict_types=1);

use Library\Bootstrap\ContainerFactory;
use Library\Configuration\ConfigurationLoader;

require_once __DIR__ . '/vendor/autoload.php';

// Resolve the same database and UTC connection as the HTTP bootstrap.
$config = (new ConfigurationLoader(__DIR__))->load();
$environment = $config->environment->value;

return [
    'paths' => ['migrations' => __DIR__ . '/database/migrations'],
    'environments' => [
        'default_migration_table' => 'phinxlog',
        'default_environment' => $environment,
        $environment => [
            'name' => $config->database->name,
            'adapter' => $config->database->driver,
            'connection' => ContainerFactory::create($config)->get(PDO::class),
        ],
    ],
];
