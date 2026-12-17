<?php
declare(strict_types=1);

namespace Library\Users;

use Library\Configuration\ConfigurationException;
use PDO;
use SensitiveParameter;

final readonly class AdminRepository
{
    public function __construct(private PDO $db)
    {
    }

    /** Serialize initializers even when two containers specify different usernames. */
    public function lock(): void
    {
        $result = $this->db->query("SELECT GET_LOCK(CONCAT(DATABASE(), '.admin-init'), 10)");
        if ((int) $result->fetchColumn() !== 1) {
            throw new ConfigurationException('Could not acquire the administrator initialization lock.');
        }
    }

    public function unlock(): void
    {
        $this->db->query("SELECT RELEASE_LOCK(CONCAT(DATABASE(), '.admin-init'))");
    }

    /** A changed username must not silently create a second privileged account. */
    public function exists(string $username): bool
    {
        $query = $this->db->prepare(<<<'SQL'
            SELECT u.username = ? AS matches_username, c.user_id IS NOT NULL AS has_credentials
            FROM users u LEFT JOIN user_credentials c ON c.user_id = u.id
            LIMIT 2
            SQL);
        $query->execute([$username]);
        $rows = $query->fetchAll();
        if (!$rows) {
            return false;
        }
        if (count($rows) !== 1 || !$rows[0]['matches_username']) {
            throw new ConfigurationException('Existing users do not match the configured administrator.');
        }
        if (!$rows[0]['has_credentials']) {
            throw new ConfigurationException('Existing administrator has no credentials.');
        }

        return true;
    }

    public function insertUser(string $id, string $username, string $givenNames, string $familyName): void
    {
        $query = $this->db->prepare(<<<'SQL'
            INSERT INTO users (id, username, given_names, family_name, created_at, updated_at)
            VALUES (?, ?, ?, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))
            SQL);
        $query->execute([$id, $username, $givenNames, $familyName]);
    }

    public function insertCredentials(string $id, #[SensitiveParameter] string $hash): void
    {
        $query = $this->db->prepare(<<<'SQL'
            INSERT INTO user_credentials (user_id, password_hash, password_changed_at)
            VALUES (?, ?, UTC_TIMESTAMP(6))
            SQL);
        $query->execute([$id, $hash]);
    }

    /** @return array{id: string, username: string, givenNames: string, familyName: string}|null */
    public function profile(string $userId): ?array
    {
        $query = $this->db->prepare(<<<'SQL'
            SELECT id, username, given_names AS givenNames, family_name AS familyName
            FROM users WHERE id = ?
            SQL);
        $query->execute([$userId]);

        return $query->fetch() ?: null;
    }

    /** @return array{id: string, password_hash: string}|null */
    public function credentials(string $username): ?array
    {
        $query = $this->db->prepare(<<<'SQL'
            SELECT u.id, c.password_hash FROM users u
            JOIN user_credentials c ON c.user_id = u.id WHERE u.username = ?
            SQL);
        $query->execute([$username]);

        return $query->fetch() ?: null;
    }

    /** Upgrade the hash only if the credential has not changed since verification. */
    public function rehash(string $id, #[SensitiveParameter] string $old, #[SensitiveParameter] string $new): void
    {
        $this->db->prepare('UPDATE user_credentials SET password_hash = ? WHERE user_id = ? AND BINARY password_hash = ?')
            ->execute([$new, $id, $old]);
    }
}
