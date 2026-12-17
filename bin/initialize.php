<?php
declare(strict_types=1);

use Library\Bootstrap\ContainerFactory;
use Library\Configuration\ConfigurationException;
use Library\Configuration\ConfigurationLoader;
use Library\Users\AdminInitializer;

require dirname(__DIR__) . '/vendor/autoload.php';

try {
    $loader = new ConfigurationLoader(dirname(__DIR__));
    $admin = $loader->loadAdmin();
    if ($admin !== null) {
        $container = ContainerFactory::create($loader->load());
        $container->get(AdminInitializer::class)->initialize($admin);
    }
} catch (ConfigurationException $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
} catch (Throwable) {
    fwrite(STDERR, "Administrator initialization failed. Check migrations and database access.\n");
    exit(1);
}
