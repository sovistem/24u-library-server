<?php
declare(strict_types=1);

use Library\Bootstrap\ApplicationFactory;

ini_set('display_errors', '0');

try {
    require __DIR__ . '/../vendor/autoload.php';

    $app = ApplicationFactory::create(dirname(__DIR__));
} catch (Throwable $error) {
    error_log('Application bootstrap failed: ' . $error::class);
    http_response_code(500);
    header('Cache-Control: no-store');
    header('Content-Type: application/problem+json');
    echo '{"type":"about:blank","title":"Internal Server Error","status":500,"code":"INTERNAL_SERVER_ERROR"}';
    exit(1);
}

$app->run();
