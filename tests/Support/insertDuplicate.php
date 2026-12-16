<?php
declare(strict_types=1);

use Library\Database\PdoFactory;
use Library\Tests\Support\IntegrationDatabase;
use Ramsey\Uuid\Uuid;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

// The parent observes this connection's pending INSERT before committing its own transaction.
$db = PdoFactory::create(IntegrationDatabase::options());
$db->exec('SET SESSION innodb_lock_wait_timeout = 10');
echo $db->query('SELECT CONNECTION_ID()')->fetchColumn(), PHP_EOL;
try {
    $db->prepare('INSERT INTO books (id, title, author_family_name, publication_year, created_at, updated_at)
        VALUES (?, ?, ?, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))')
        ->execute([Uuid::uuid7()->toString(), $argv[1], 'Čapek', 1936]);
    exit(1);
} catch (PDOException $error) {
    exit($error->errorInfo[1] === 1062 && str_contains($error->errorInfo[2], 'uq_books_identity') ? 0 : 2);
}
