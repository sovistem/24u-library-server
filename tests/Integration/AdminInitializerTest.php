<?php
declare(strict_types=1);

namespace Library\Tests\Integration;

use Library\Database\Transaction;
use Library\Configuration\Options\AdminOptions;
use Library\Database\PdoFactory;
use Library\Tests\Support\IntegrationDatabase;
use Library\Tests\Support\UuidAssertions;
use Library\Users\AdminInitializer;
use Library\Users\AdminRepository;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use RuntimeException;

/** Check startup against the migrated, disposable database. */
final class AdminInitializerTest extends TestCase
{
    private PDO $db;
    private AdminInitializer $initializer;

    /** Share one connection so both inserts participate in the startup transaction. */
    protected function setUp(): void
    {
        $this->db = PdoFactory::create(IntegrationDatabase::options());
        $this->initializer = new AdminInitializer(new Transaction($this->db), new AdminRepository($this->db));
    }

    /** Remove committed test data, including credentials through the foreign key. */
    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->exec("DELETE FROM users WHERE username = 'startup-test'");
        }
    }

    /** Restarting with a changed or removed secret must preserve the original account. */
    public function testRestartPreservesAccount(): void
    {
        $password = bin2hex(random_bytes(32));
        $this->initializer->initialize(new AdminOptions('startup-test', 'Test', 'Admin', $password));
        $sql = 'SELECT * FROM users JOIN user_credentials ON user_id = id';
        $row = $this->db->query($sql)->fetch();
        UuidAssertions::assertVersion7($row['id']);
        self::assertSame('argon2id', password_get_info($row['password_hash'])['algoName']);
        self::assertTrue(password_verify($password, $row['password_hash']));

        $this->initializer->initialize(new AdminOptions('STARTUP-TEST', 'Changed', 'Name', 'replacement'));
        $this->initializer->initialize(new AdminOptions('startup-test', 'Test', 'Admin', null));
        self::assertTrue([$row] === $this->db->query($sql)->fetchAll());
    }

    /** A missing first-start secret must leave no orphan user. */
    public function testMissingPasswordStopsStartup(): void
    {
        try {
            $this->initializer->initialize(new AdminOptions('startup-test', 'Test', 'Admin', null));
            self::fail('Expected missing secret to stop startup.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('INITIAL_ADMIN_PASSWORD', $error->getMessage());
        }
        self::assertFalse($this->db->inTransaction());
        self::assertSame(0, $this->db->query('SELECT COUNT(*) FROM users')->fetchColumn());
    }

    /** Startup must never silently set a password on an incomplete existing account. */
    public function testIncompleteAccountStopsStartup(): void
    {
        (new AdminRepository($this->db))->insertUser(Uuid::uuid7()->toString(), 'startup-test', 'Test', 'Admin');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('no credentials');
        $this->initializer->initialize(new AdminOptions('startup-test', 'Test', 'Admin', 'replacement'));
    }

    /** A configuration change must never provision another privileged user. */
    public function testChangedUsernameStopsStartup(): void
    {
        $this->initializer->initialize(new AdminOptions('startup-test', 'Test', 'Admin', bin2hex(random_bytes(32))));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('do not match');
        $this->initializer->initialize(new AdminOptions('other', 'Test', 'Admin', 'replacement'));
    }

    /** Fail the second insert on the real connection to verify rollback of the first one. */
    public function testCredentialFailureRollsBackUser(): void
    {
        $options = IntegrationDatabase::options();
        $db = new class ($options->dsn(), $options->username, $options->password()) extends PDO {
            public function prepare(string $query, array $options = []): PDOStatement|false
            {
                if (str_contains($query, 'INSERT INTO user_credentials')) {
                    throw new RuntimeException('Simulated credential failure.');
                }

                return parent::prepare($query, $options);
            }
        };
        $initializer = new AdminInitializer(new Transaction($db), new AdminRepository($db));
        try {
            $initializer->initialize(new AdminOptions('startup-test', 'Test', 'Admin', bin2hex(random_bytes(32))));
            self::fail('Expected the credential insert to fail.');
        } catch (RuntimeException $error) {
            self::assertSame('Simulated credential failure.', $error->getMessage());
        }

        self::assertFalse($db->inTransaction());
        self::assertSame(0, $this->db->query('SELECT COUNT(*) FROM users')->fetchColumn());
    }
}
