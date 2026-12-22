<?php
declare(strict_types=1);

namespace Library\Tests\Integration;

use Library\Database\Transaction;
use Library\Auth\LoginAttemptRepository;
use Library\Auth\SessionRepository;
use Library\Auth\SessionService;
use Library\Bootstrap\ContainerFactory;
use Library\Database\PdoFactory;
use Library\Tests\Support\IntegrationDatabase;
use Library\Tests\Support\UuidAssertions;
use Library\Tests\Support\TestConfiguration;
use Library\Users\AdminRepository;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use RuntimeException;

/** Exercise committed session changes against the disposable MariaDB instance. */
final class SessionServiceTest extends TestCase
{
    private SessionService $service;
    private PDO $db;
    private string $user;

    /** Use the application container to ensure both classes share the transaction connection. */
    protected function setUp(): void
    {
        $config = TestConfiguration::create(database: IntegrationDatabase::options());
        $container = ContainerFactory::create($config);
        $this->service = $container->get(SessionService::class);
        $this->db = $container->get(PDO::class);
        $this->user = Uuid::uuid7()->toString();
        (new AdminRepository($this->db))->insertUser($this->user, 'session-test', 'Test', 'User');
    }

    /** The user foreign key removes all session history created by each test. */
    protected function tearDown(): void
    {
        if (isset($this->db, $this->user)) {
            $this->db->prepare('DELETE FROM users WHERE id = ?')->execute([$this->user]);
        }
    }

    /** Check the binary format independently and ensure rotation invalidates the previous access. */
    public function testRotationAndCommittedReuse(): void
    {
        $first = $this->service->start($this->user);
        $row = $this->db->query('SELECT s.id, s.access_token_hash, r.token_hash
            FROM auth_sessions s JOIN refresh_tokens r ON r.session_id = s.id')->fetch();
        UuidAssertions::assertVersion7($row['id']);
        self::assertTrue(hash('sha256', $first->access(), true) === $row['access_token_hash']);
        self::assertTrue(hash('sha256', $first->refresh(), true) === $row['token_hash']);
        self::assertSame($this->user, $this->service->userIdForAccess($first->access()));
        self::assertNull($this->service->userIdForAccess($first->refresh()));
        self::assertNull($this->service->refresh($first->access()));

        $second = $this->service->refresh($first->refresh());
        self::assertNotNull($second);
        self::assertTrue($first->refresh() !== $second->refresh());
        self::assertEquals($first->sessionExpiresAt, $second->sessionExpiresAt);
        self::assertNull($this->service->userIdForAccess($first->access()));
        self::assertSame($this->user, $this->service->userIdForAccess($second->access()));

        self::assertNull($this->service->refresh($first->refresh()));
        $observer = PdoFactory::create(IntegrationDatabase::options());
        self::assertSame(1, $observer->query('SELECT COUNT(*) FROM auth_sessions WHERE revoked_at IS NOT NULL')->fetchColumn());
        self::assertNull($this->service->userIdForAccess($second->access()));
        self::assertNull($this->service->refresh($second->refresh()));
    }

    /** Access expiry still permits renewal, but neither a dead session nor an expired refresh does. */
    public function testExpiration(): void
    {
        $first = $this->service->start($this->user);
        $this->db->exec('UPDATE auth_sessions SET access_token_expires_at = UTC_TIMESTAMP(6),
            expires_at = UTC_TIMESTAMP(6) + INTERVAL 30 SECOND');
        self::assertNull($this->service->userIdForAccess($first->access()));
        $second = $this->service->refresh($first->refresh());
        self::assertNotNull($second);
        self::assertEquals($second->sessionExpiresAt, $second->accessExpiresAt);
        $this->db->exec('UPDATE refresh_tokens SET expires_at = UTC_TIMESTAMP(6)');
        self::assertNull($this->service->refresh($second->refresh()));

        $other = $this->service->start($this->user);
        $this->db->exec('UPDATE auth_sessions SET expires_at = UTC_TIMESTAMP(6)');
        self::assertNull($this->service->userIdForAccess($other->access()));
        self::assertNull($this->service->refresh($other->refresh()));
    }

    /** A conflicting logout must leave both sessions alive. Only the matching device is replaced. */
    public function testReplacementAndLogout(): void
    {
        $a = $this->service->start($this->user);
        $b = $this->service->start($this->user);
        self::assertFalse($this->service->logout($a->refresh(), $b->access()));
        self::assertSame($this->user, $this->service->userIdForAccess($a->access()));
        self::assertSame($this->user, $this->service->userIdForAccess($b->access()));
        $c = $this->service->start($this->user, $a->refresh());
        self::assertNull($this->service->userIdForAccess($a->access()));
        self::assertNull($this->service->refresh($a->refresh()));
        self::assertTrue($this->service->logout($c->refresh(), $c->access()));
        self::assertTrue($this->service->logout($c->refresh()));
        self::assertNull($this->service->userIdForAccess($c->access()));
        self::assertSame($this->user, $this->service->userIdForAccess($b->access()));
        self::assertTrue($this->service->logout(null, $b->access()));
        self::assertNull($this->service->refresh($b->refresh()));
        self::assertTrue($this->service->logout(null));
    }

    /** A failed insert must roll back revocation of the previous browser session. */
    public function testReplacementRollback(): void
    {
        $first = $this->service->start($this->user);
        try {
            $this->service->start(Uuid::uuid7()->toString(), $first->refresh());
            self::fail('Expected the user foreign key to reject the new session.');
        } catch (PDOException $error) {
            self::assertSame(1452, $error->errorInfo[1]);
        }
        self::assertFalse($this->db->inTransaction());
        self::assertSame($this->user, $this->service->userIdForAccess($first->access()));
        self::assertNotNull($this->service->refresh($first->refresh()));
    }

    /** A failed final insert must restore both the old access hash and the unconsumed refresh. */
    public function testRotationRollback(): void
    {
        $first = $this->service->start($this->user);
        $options = IntegrationDatabase::options();
        $db = new class ($options->dsn(), $options->username, $options->password()) extends PDO {
            public function prepare(string $query, array $options = []): PDOStatement|false
            {
                if (str_contains($query, 'INSERT INTO refresh_tokens')) {
                    throw new RuntimeException('Simulated refresh insert failure.');
                }

                return parent::prepare($query, $options);
            }
        };
        $config = TestConfiguration::create();
        $service = new SessionService(new Transaction($db), new SessionRepository($db), $config->tokens,
            new LoginAttemptRepository($db, $config->login));
        try {
            $service->refresh($first->refresh());
            self::fail('Expected the new refresh insert to fail.');
        } catch (RuntimeException $error) {
            self::assertSame('Simulated refresh insert failure.', $error->getMessage());
        }

        self::assertFalse($db->inTransaction());
        self::assertSame($this->user, $this->service->userIdForAccess($first->access()));
        $second = $this->service->refresh($first->refresh());
        self::assertNotNull($second);
        self::assertTrue($this->service->logout($second->refresh()));
        self::assertNull($this->service->userIdForAccess($second->access()));
    }

    /** Hold the parent row until both workers are waiting to rotate the same refresh token. */
    public function testConcurrentRefresh(): void
    {
        $pair = $this->service->start($this->user);
        $this->db->beginTransaction();
        $this->db->query('SELECT id FROM auth_sessions FOR UPDATE')->fetchAll();
        $workers = [];
        $connections = [];
        try {
            for ($i = 0; $i < 2; $i++) {
                $process = proc_open([PHP_BINARY, __DIR__ . '/../Support/refreshSession.php'],
                    [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes);
                self::assertIsResource($process);
                $workers[] = [$process, $pipes[1]];
                fwrite($pipes[0], $pair->refresh());
                fclose($pipes[0]);
                $connections[] = (int) fgets($pipes[1]);
            }
            $pending = $this->db->prepare("SELECT COUNT(*) FROM information_schema.PROCESSLIST
                WHERE ID IN (?, ?) AND INFO LIKE '%FOR UPDATE%'");
            $deadline = microtime(true) + 5;
            do {
                $pending->execute($connections);
                $waiting = $pending->fetchColumn();
                if ($waiting === 2) {
                    break;
                }
                usleep(10000);
            } while (microtime(true) < $deadline);
        } finally {
            $this->db->rollBack();
            foreach ($workers as [$process, $output]) {
                $results[] = stream_get_contents($output);
                fclose($output);
                $exits[] = proc_close($process);
            }
        }

        self::assertSame(2, $waiting);
        self::assertSame([0, 0], $exits);
        self::assertEqualsCanonicalizing(['rotated', 'rejected'], $results);
        self::assertSame(2, $this->db->query('SELECT COUNT(*) FROM refresh_tokens')->fetchColumn());
        self::assertSame(1, $this->db->query('SELECT COUNT(*) FROM auth_sessions WHERE revoked_at IS NOT NULL')->fetchColumn());
    }
}
