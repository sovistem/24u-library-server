<?php
declare(strict_types=1);

namespace Library\Auth;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Ramsey\Uuid\Uuid;
use SensitiveParameter;

final readonly class SessionRepository
{
    private const string TIMESTAMP = 'Y-m-d H:i:s.u';

    public function __construct(private PDO $db)
    {
    }

    /** Sample the database clock after acquiring any required locks. */
    public function now(): DateTimeImmutable
    {
        $utc = $this->db->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn();

        return new DateTimeImmutable($utc, new DateTimeZone('UTC'));
    }

    public function insertSession(string $id, string $userId, TokenPair $pair): void
    {
        $this->db->prepare(<<<'SQL'
            INSERT INTO auth_sessions
                (id, user_id, access_token_hash, access_token_expires_at, created_at, expires_at)
            VALUES (?, ?, ?, ?, ?, ?)
            SQL)->execute([
                $id, $userId, TokenPair::digest($pair->access()),
                $pair->accessExpiresAt->format(self::TIMESTAMP),
                $pair->issuedAt->format(self::TIMESTAMP),
                $pair->sessionExpiresAt->format(self::TIMESTAMP),
            ]);
    }

    public function insertRefresh(string $sessionId, TokenPair $pair): void
    {
        $this->db->prepare(<<<'SQL'
            INSERT INTO refresh_tokens (id, session_id, token_hash, created_at, expires_at)
            VALUES (?, ?, ?, ?, ?)
            SQL)->execute([
                Uuid::uuid7()->toString(), $sessionId, TokenPair::digest($pair->refresh()),
                $pair->issuedAt->format(self::TIMESTAMP),
                $pair->sessionExpiresAt->format(self::TIMESTAMP),
            ]);
    }

    /** @return array{id: string, user_id: string}|null */
    public function activeAccess(#[SensitiveParameter] string $hash): ?array
    {
        $query = $this->db->prepare(<<<'SQL'
            SELECT id, user_id FROM auth_sessions
            WHERE access_token_hash = ? AND revoked_at IS NULL
              AND access_token_expires_at > UTC_TIMESTAMP(6) AND expires_at > UTC_TIMESTAMP(6)
            SQL);
        $query->execute([$hash]);

        return $query->fetch() ?: null;
    }

    /** Resolve the immutable parent ID without taking a lock on the child row. */
    public function sessionIdForRefresh(#[SensitiveParameter] string $hash): ?string
    {
        $query = $this->db->prepare('SELECT session_id FROM refresh_tokens WHERE token_hash = ?');
        $query->execute([$hash]);

        return $query->fetchColumn() ?: null;
    }

    /** Lock the parent first. A locking reread sees consumption committed while we waited. */
    public function lockRefresh(string $sessionId, #[SensitiveParameter] string $hash): ?array
    {
        $query = $this->db->prepare(<<<'SQL'
            SELECT id, expires_at FROM auth_sessions WHERE id = ? AND revoked_at IS NULL FOR UPDATE
            SQL);
        $query->execute([$sessionId]);
        $session = $query->fetch();
        if (!$session) {
            return null;
        }

        $query = $this->db->prepare(<<<'SQL'
            SELECT id AS refresh_id, consumed_at, expires_at AS refresh_expires_at
            FROM refresh_tokens WHERE session_id = ? AND token_hash = ? FOR UPDATE
            SQL);
        $query->execute([$session['id'], $hash]);
        $token = $query->fetch();

        return $token ? $session + $token : null;
    }

    public function rotate(string $sessionId, string $refreshId, TokenPair $pair): void
    {
        $this->db->prepare('UPDATE refresh_tokens SET consumed_at = ? WHERE id = ?')
            ->execute([$pair->issuedAt->format(self::TIMESTAMP), $refreshId]);
        $this->db->prepare(<<<'SQL'
            UPDATE auth_sessions SET access_token_hash = ?, access_token_expires_at = ? WHERE id = ?
            SQL)->execute([
                TokenPair::digest($pair->access()), $pair->accessExpiresAt->format(self::TIMESTAMP), $sessionId,
            ]);
        $this->insertRefresh($sessionId, $pair);
    }

    public function revoke(string $sessionId): void
    {
        $this->db->prepare(<<<'SQL'
            UPDATE auth_sessions SET revoked_at = UTC_TIMESTAMP(6)
            WHERE id = ? AND revoked_at IS NULL AND expires_at > UTC_TIMESTAMP(6)
            SQL)->execute([$sessionId]);
    }

    /** Match the current access hash in the write itself, even if a refresh raced logout. */
    public function revokeAccess(#[SensitiveParameter] string $hash): void
    {
        $this->db->prepare(<<<'SQL'
            UPDATE auth_sessions SET revoked_at = UTC_TIMESTAMP(6)
            WHERE access_token_hash = ? AND revoked_at IS NULL
              AND access_token_expires_at > UTC_TIMESTAMP(6) AND expires_at > UTC_TIMESTAMP(6)
            SQL)->execute([$hash]);
    }
}
