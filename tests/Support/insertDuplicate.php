<?php
declare(strict_types=1);

use Library\Books\BookWrite;
use Library\Books\CatalogRepository;
use Library\Books\DuplicateBookException;
use Library\Database\PdoFactory;
use Library\Tests\Support\IntegrationDatabase;
use Ramsey\Uuid\Uuid;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

// The parent observes this connection's pending INSERT before committing its own transaction.
$db = PdoFactory::create(IntegrationDatabase::options());
$db->exec('SET SESSION innodb_lock_wait_timeout = 10');
echo $db->query('SELECT CONNECTION_ID()')->fetchColumn(), PHP_EOL;
try {
    $book = new BookWrite($_SERVER['argv'][1], '', 'Čapek', 1936, null, null);
    (new CatalogRepository($db))->insert(Uuid::uuid7()->toString(), $book);
    exit(1);
} catch (DuplicateBookException) {
    exit(0);
}
