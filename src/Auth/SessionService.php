<?php
declare(strict_types=1);

namespace Library\Auth;

use DateTimeImmutable;
use DateTimeZone;
use Library\Configuration\Options\TokenOptions;
use PDO;
use Ramsey\Uuid\Uuid;
use SensitiveParameter;
use Throwable;

final readonly class SessionService
{
    public function __construct(
        private PDO $db,
        private SessionRepository $sessions,
        private TokenOptions $options,
        private LoginAttemptRepository $attempts
    ) {
    }

    /** Call only after successful credential verification. */
    public function start(
        string $userId,
        #[SensitiveParameter] ?string $previousRefresh = null,
        ?string $reservation = null
    ): TokenPair {
        $previousId = $previousRefresh === null ? null
            : $this->sessions->sessionIdForRefresh(TokenPair::digest($previousRefresh));

        return $this->transaction(function () use ($userId, $previousId, $reservation): TokenPair {
            if ($reservation !== null) {
                $this->attempts->remove($reservation);
            }
            if ($previousId !== null) {
                $this->sessions->revoke($previousId);
            }

            $now = $this->sessions->now();
            $end = $now->modify("+{$this->options->sessionTtlSeconds} seconds");
            $pair = new TokenPair($this->options, $now, $end);
            $id = Uuid::uuid7()->toString();
            $this->sessions->insertSession($id, $userId, $pair);
            $this->sessions->insertRefresh($id, $pair);

            return $pair;
        });
    }

    public function userIdForAccess(#[SensitiveParameter] string $access): ?string
    {
        return $this->sessions->activeAccess(TokenPair::digest($access))['user_id'] ?? null;
    }

    /** Invalid tokens and reuse have the same public outcome. Reuse must commit the revocation. */
    public function refresh(#[SensitiveParameter] string $refresh): ?TokenPair
    {
        $hash = TokenPair::digest($refresh);
        $id = $this->sessions->sessionIdForRefresh($hash);
        if ($id === null) {
            return null;
        }

        return $this->transaction(function () use ($id, $hash): ?TokenPair {
            $session = $this->sessions->lockRefresh($id, $hash);
            if ($session === null) {
                return null;
            }

            $now = $this->sessions->now();
            $end = new DateTimeImmutable($session['expires_at'], new DateTimeZone('UTC'));
            if ($end <= $now) {
                return null;
            }
            if ($session['consumed_at'] !== null) {
                $this->sessions->revoke($session['id']);
                return null;
            }
            if ($session['refresh_expires_at'] <= $now->format('Y-m-d H:i:s.u')) {
                return null;
            }

            $pair = new TokenPair($this->options, $now, $end);
            $this->sessions->rotate($session['id'], $session['refresh_id'], $pair);

            return $pair;
        });
    }

    /** False means two valid credentials identified different sessions. */
    public function logout(
        #[SensitiveParameter] ?string $refresh,
        #[SensitiveParameter] ?string $access = null
    ): bool {
        if ($refresh === null) {
            if ($access !== null) {
                $this->sessions->revokeAccess(TokenPair::digest($access));
            }
            return true;
        }

        $hash = TokenPair::digest($refresh);
        $id = $this->sessions->sessionIdForRefresh($hash);
        if ($id === null) {
            return true;
        }

        return $this->transaction(function () use ($id, $hash, $access): bool {
            $session = $this->sessions->lockRefresh($id, $hash);
            if ($session === null) {
                return true;
            }

            $now = $this->sessions->now()->format('Y-m-d H:i:s.u');
            if ($session['expires_at'] <= $now || $session['refresh_expires_at'] <= $now) {
                return true;
            }
            if ($access !== null && $session['consumed_at'] === null) {
                $bearer = $this->sessions->activeAccess(TokenPair::digest($access));
                if ($bearer !== null && $bearer['id'] !== $session['id']) {
                    return false;
                }
            }

            $this->sessions->revoke($session['id']);
            return true;
        });
    }

    private function transaction(#[SensitiveParameter] callable $operation): mixed
    {
        $this->db->beginTransaction();
        try {
            $result = $operation();
            $this->db->commit();

            return $result;
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
    }
}
