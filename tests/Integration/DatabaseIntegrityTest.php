<?php
declare(strict_types=1);

namespace Library\Tests\Integration;

use Library\Database\PdoFactory;
use Library\Tests\Support\IntegrationDatabase;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;

/** Exercise MariaDB constraints directly so application validation cannot mask a schema regression. */
final class DatabaseIntegrityTest extends TestCase
{
    private PDO $db;

    protected function setUp(): void
    {
        $this->db = PdoFactory::create(IntegrationDatabase::options());
        $this->db->beginTransaction();
    }

    protected function tearDown(): void
    {
        if (isset($this->db) && $this->db->inTransaction()) {
            $this->db->rollBack();
        }
    }

    /** Return the generated UUID for a subsequent lookup through the native MariaDB UUID column. */
    private function insertBook(
        string $title = 'Válka s mloky',
        string $given = '',
        string $family = 'Čapek',
        int $year = 1936,
        ?string $rating = null
    ): string {
        $id = Uuid::uuid7()->toString();
        $this->db->prepare(<<<'SQL'
            INSERT INTO books (id, title, author_given_names, author_family_name, publication_year,
                rating, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))
            SQL)->execute([$id, $title, $given, $family, $year, $rating]);

        return $id;
    }

    /** Verify the expected MariaDB error and constraint instead of accepting any failed statement. */
    private function assertRejected(int $code, string $constraint, callable $write): void
    {
        try {
            $write();
            self::fail("Expected violation of $constraint");
        } catch (PDOException $error) {
            self::assertSame($code, $error->errorInfo[1]);
            self::assertStringContainsString($constraint, $error->errorInfo[2]);
        }
    }

    /** A missing given name and an explicit empty string must produce the same identity. */
    public function testUuidAndBookIdentity(): void
    {
        $id = Uuid::uuid7()->toString();
        $this->db->prepare(<<<'SQL'
            INSERT INTO books (id, title, author_family_name, publication_year, created_at, updated_at)
            VALUES (?, ?, ?, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))
            SQL)->execute([$id, 'Válka s mloky', 'Čapek', 1936]);
        $query = $this->db->prepare('SELECT id, author_given_names, rating FROM books WHERE id = ?');
        $query->execute([$id]);
        self::assertSame(['id' => $id, 'author_given_names' => '', 'rating' => null], $query->fetch());
        $this->assertRejected(1062, 'uq_books_identity', fn() => $this->insertBook('VÁLKA S MLOKY', '', 'čapek'));
        $this->insertBook(family: 'Capek');
        $this->insertBook(given: 'Karel');
        $this->insertBook(year: 1937);
        self::assertSame(4, $this->db->query('SELECT COUNT(*) FROM books')->fetchColumn());

        // Search can ignore accents without weakening the unique index.
        $search = $this->db->prepare(
            'SELECT COUNT(*) FROM books WHERE author_family_name COLLATE utf8mb4_uca1400_ai_ci LIKE ?'
        );
        $search->execute(['%capek%']);
        self::assertSame(4, $search->fetchColumn());
    }

    /** Four-byte characters fill each indexed column. The last character must still distinguish books. */
    public function testFullLengthCompositeIndex(): void
    {
        $full = str_repeat('📚', 255);
        $different = str_repeat('📚', 254) . '🌸';
        $id = $this->insertBook($full, $full, $full);
        $this->insertBook($different, $full, $full);
        $this->insertBook($full, $different, $full);
        $this->insertBook($full, $full, $different);
        $this->assertRejected(1062, 'uq_books_identity', fn() => $this->insertBook($full, $full, $full));
        $query = $this->db->prepare('SELECT title, author_given_names, author_family_name FROM books WHERE id = ?');
        $query->execute([$id]);
        self::assertSame([$full, $full, $full], $query->fetch(PDO::FETCH_NUM));
    }

    /** Native PDO returns DECIMAL as a string, including the trailing fractional zero. */
    public function testAllowedRatingsRoundTripExactly(): void
    {
        $query = $this->db->prepare('SELECT rating FROM books WHERE id = ?');
        foreach (['0.5', '1.0', '1.5', '2.0', '2.5', '3.0', '3.5', '4.0', '4.5', '5.0'] as $rating) {
            $query->execute([$this->insertBook(title: "Rating $rating", rating: $rating)]);
            self::assertSame($rating, $query->fetchColumn());
        }
    }

    /** Check the stored one-decimal value. Extra precision must be rejected before insertion by the API. */
    #[DataProvider('invalidRatings')]
    public function testRatingConstraint(string $rating): void
    {
        $this->assertRejected(4025, 'ck_books_rating', fn() => $this->insertBook(rating: $rating));
    }

    /** Cover both bounds and a value between allowed half steps. */
    public static function invalidRatings(): iterable
    {
        yield ['0.0'];
        yield ['3.7'];
        yield ['5.5'];
    }

    /** A failed write must allow the caller to roll back earlier writes in the same transaction. */
    public function testRollbackAfterInvalidYear(): void
    {
        $id = $this->insertBook();
        $this->assertRejected(4025, 'ck_books_publication_year', fn() => $this->insertBook(year: 0));
        $this->db->rollBack();
        $query = $this->db->prepare('SELECT COUNT(*) FROM books WHERE id = ?');
        $query->execute([$id]);
        self::assertSame(0, $query->fetchColumn());
    }

    /** A competing INSERT already running on the server must lose once the first writer commits. */
    public function testConcurrentBookIdentity(): void
    {
        $title = 'Race ' . Uuid::uuid7()->toString();
        $id = $this->insertBook(title: $title);
        $worker = proc_open(
            [PHP_BINARY, __DIR__ . '/../Support/insertDuplicate.php', $title],
            [1 => ['pipe', 'w']],
            $pipes
        );
        self::assertIsResource($worker);
        try {
            $connection = (int) fgets($pipes[1]);
            self::assertGreaterThan(0, $connection);
            $pending = $this->db->prepare("SELECT COUNT(*) FROM information_schema.PROCESSLIST
                WHERE ID = ? AND INFO LIKE 'INSERT INTO books%'");
            $deadline = microtime(true) + 5;
            do {
                $pending->execute([$connection]);
                $insertStarted = $pending->fetchColumn() === 1;
                if ($insertStarted) {
                    break;
                }
                usleep(10000);
            } while (microtime(true) < $deadline);
            self::assertTrue($insertStarted, 'Second INSERT never reached MariaDB.');
            $this->db->commit();
        } finally {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            fclose($pipes[1]);
            $result = proc_close($worker);
        }

        try {
            self::assertSame(0, $result, 'Expected a duplicate key error on the second connection.');
            $query = $this->db->prepare('SELECT id FROM books WHERE title = ?');
            $query->execute([$title]);
            self::assertSame([$id], $query->fetchAll(PDO::FETCH_COLUMN));
        } finally {
            $this->db->prepare('DELETE FROM books WHERE title = ?')->execute([$title]);
        }
    }

    /** Binary keys must preserve null bytes and cascading deletion must reach refresh history. */
    public function testBinaryHashLookupAndUserCascade(): void
    {
        $user = Uuid::uuid7()->toString();
        $session = Uuid::uuid7()->toString();
        $refresh = Uuid::uuid7()->toString();
        $accessHash = "\0" . random_bytes(31);
        $refreshHash = random_bytes(31) . "\0";
        $credentials = $this->db->prepare('INSERT INTO user_credentials (user_id, password_hash, password_changed_at)
            VALUES (?, ?, UTC_TIMESTAMP(6))');
        $this->assertRejected(1452, 'fk_user_credentials_users', fn() => $credentials->execute([$user, 'fixture']));
        $this->db->prepare('INSERT INTO users (id, username, given_names, family_name, created_at, updated_at)
            VALUES (?, ?, ?, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))')->execute([$user, 'test', 'Test', 'User']);
        $credentials->execute([$user, 'fixture']);
        $this->db->prepare('INSERT INTO auth_sessions
            (id, user_id, access_token_hash, access_token_expires_at, created_at, expires_at)
            VALUES (?, ?, ?, UTC_TIMESTAMP(6) + INTERVAL 15 MINUTE, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6) + INTERVAL 8 HOUR)')
            ->execute([$session, $user, $accessHash]);
        $this->db->prepare('INSERT INTO refresh_tokens (id, session_id, token_hash, created_at, expires_at)
            VALUES (?, ?, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6) + INTERVAL 8 HOUR)')
            ->execute([$refresh, $session, $refreshHash]);
        $lookup = $this->db->prepare('SELECT s.id, r.id FROM auth_sessions s JOIN refresh_tokens r ON r.session_id = s.id
            WHERE s.access_token_hash = ? AND r.token_hash = ?');
        $lookup->execute([$accessHash, $refreshHash]);
        self::assertSame([$session, $refresh], $lookup->fetch(PDO::FETCH_NUM));
        $this->db->prepare('DELETE FROM users WHERE id = ?')->execute([$user]);
        self::assertSame(0, $this->db->query('SELECT COUNT(*) FROM user_credentials')->fetchColumn());
        self::assertSame(0, $this->db->query('SELECT COUNT(*) FROM auth_sessions')->fetchColumn());
        self::assertSame(0, $this->db->query('SELECT COUNT(*) FROM refresh_tokens')->fetchColumn());
    }
}
