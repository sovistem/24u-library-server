<?php
declare(strict_types=1);

namespace Library\Auth;

use Library\Configuration\Options\LoginOptions;
use PDO;
use Ramsey\Uuid\Uuid;
use SensitiveParameter;

final readonly class LoginAttemptRepository
{
    public function __construct(private PDO $db, private LoginOptions $options)
    {
    }

    /** Serialize the count and autocommitted reservation, never the password check. */
    public function reserve(#[SensitiveParameter] string $address): string
    {
        if (!filter_var($address, FILTER_VALIDATE_IP) || $this->db->inTransaction()) {
            throw new LoginLimitException();
        }
        $ip = inet_pton($address);
        // IPv4-mapped IPv6 addresses share the IPv4 budget.
        if (strlen($ip) === 16 && str_starts_with($ip, str_repeat("\0", 10) . "\xff\xff")) {
            $ip = substr($ip, 12);
        }

        $cleanup = $this->db->prepare(<<<'SQL'
            DELETE FROM login_attempts WHERE attempted_at <= UTC_TIMESTAMP(6) - INTERVAL ? SECOND
            ORDER BY attempted_at LIMIT 100
            SQL);
        $cleanup->execute([$this->options->windowSeconds]);

        $name = $this->db->prepare("SELECT SHA2(CONCAT(DATABASE(), '.login.', HEX(?)), 256)");
        $name->execute([$ip]);
        $lock = $name->fetchColumn();
        $acquire = $this->db->prepare('SELECT GET_LOCK(?, 2)');
        $acquire->execute([$lock]);
        if ((int) $acquire->fetchColumn() !== 1) {
            throw new LoginLimitException();
        }

        try {
            $check = $this->db->prepare(<<<'SQL'
                SELECT COUNT(*) AS attempts,
                       TIMESTAMPDIFF(MICROSECOND, MIN(attempted_at), UTC_TIMESTAMP(6)) AS age_us
                FROM login_attempts
                WHERE ip_address = ? AND attempted_at > UTC_TIMESTAMP(6) - INTERVAL ? SECOND
                SQL);
            $check->execute([$ip, $this->options->windowSeconds]);
            $row = $check->fetch();
            if ($row['attempts'] >= $this->options->maxAttempts) {
                $remaining = $this->options->windowSeconds - intdiv((int) $row['age_us'], 1000000);
                throw new LoginLimitException(max(1, $remaining));
            }

            $id = Uuid::uuid7()->toString();
            $this->db->prepare('INSERT INTO login_attempts (id, ip_address, attempted_at) VALUES (?, ?, UTC_TIMESTAMP(6))')
                ->execute([$id, $ip]);

            return $id;
        } finally {
            $this->db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
        }
    }

    public function remove(string $id): void
    {
        $this->db->prepare('DELETE FROM login_attempts WHERE id = ?')->execute([$id]);
    }
}
