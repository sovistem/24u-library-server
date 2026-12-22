<?php
declare(strict_types=1);

namespace Library\Auth;

use Library\Users\AdminRepository;
use PDOException;
use SensitiveParameter;

final readonly class LoginService
{
    public function __construct(
        private LoginAttemptRepository $attempts,
        private AdminRepository $admins,
        private SessionService $sessions
    ) {
    }

    public function login(
        string $username,
        #[SensitiveParameter] string $password,
        #[SensitiveParameter] string $address,
        #[SensitiveParameter] ?string $previousRefresh
    ): ?TokenPair {
        try {
            return $this->attempt($username, $password, $address, $previousRefresh);
        } catch (PDOException $error) {
            // Fail closed: a database problem must never look like a wrong password or skip the limiter.
            throw new LoginUnavailableException($error);
        }
    }

    private function attempt(
        string $username,
        #[SensitiveParameter] string $password,
        #[SensitiveParameter] string $address,
        #[SensitiveParameter] ?string $previousRefresh
    ): ?TokenPair {
        $reservation = $this->attempts->reserve($address);
        $account = $this->admins->credentials($username);
        $hash = $account['password_hash'] ?? $this->dummyHash();
        // Verify first, even for unknown users, so response time does not reveal which usernames exist.
        if (!password_verify($password, $hash) || $account === null) {
            return null;
        }

        if (password_needs_rehash($hash, PASSWORD_ARGON2ID)) {
            $this->admins->rehash($account['id'], $hash, password_hash($password, PASSWORD_ARGON2ID));
        }

        return $this->sessions->start($account['id'], $previousRefresh, $reservation);
    }

    /** A synthetic salt and digest force the same Argon2id work for unknown usernames. */
    private function dummyHash(): string
    {
        return sprintf(
            '$argon2id$v=19$m=%d,t=%d,p=%d$%s$%s',
            PASSWORD_ARGON2_DEFAULT_MEMORY_COST,
            PASSWORD_ARGON2_DEFAULT_TIME_COST,
            PASSWORD_ARGON2_DEFAULT_THREADS,
            str_repeat('A', 22),
            str_repeat('A', 43)
        );
    }
}
