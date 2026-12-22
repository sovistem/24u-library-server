<?php
declare(strict_types=1);

namespace Library\Auth;

use DateTimeImmutable;
use DateTimeZone;
use Library\Configuration\Options\TokenOptions;
use Library\Database\Transaction;
use Ramsey\Uuid\Uuid;
use SensitiveParameter;

final readonly class SessionService
{
    public function __construct(
        private Transaction $transaction,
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

        return $this->transaction->run(function () use ($userId, $previousId, $reservation): TokenPair {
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

        return $this->transaction->run(function () use ($id, $hash): ?TokenPair {
            $session = $this->sessions->lockRefresh($id, $hash);
            if ($session === null) {
                return null;
            }

            $now = $this->sessions->now();
            $end = $this->utc($session['expires_at']);
            if ($end <= $now) {
                return null;
            }
            if ($session['consumed_at'] !== null) {
                $this->sessions->revoke($session['id']);
                return null;
            }
            if ($this->utc($session['refresh_expires_at']) <= $now) {
                return null;
            }

            $pair = new TokenPair($this->options, $now, $end);
            $this->sessions->rotate($session['id'], $session['refresh_id'], $pair);

            return $pair;
        });
    }

    /**
     * Revoke the session identified by the refresh cookie (or by the Bearer token when no cookie is sent).
     *
     * Returns true (logout is idempotent) when: there is no cookie; the cookie is unknown, already
     * revoked or expired; or the session was revoked now. Returns false only when the cookie and a
     * still-active Bearer token belong to different sessions (HTTP 409).
     */
    public function logout(
        #[SensitiveParameter] ?string $refresh,
        #[SensitiveParameter] ?string $access = null
    ): bool {
        if ($refresh === null) {
            // No cookie: fall back to the Bearer token, if any.
            if ($access !== null) {
                $this->sessions->revokeAccess(TokenPair::digest($access));
            }
            return true;
        }

        $hash = TokenPair::digest($refresh);
        $id = $this->sessions->sessionIdForRefresh($hash);
        if ($id === null) {
            return true; // Unknown cookie: nothing to revoke.
        }

        return $this->transaction->run(function () use ($id, $hash, $access): bool {
            $session = $this->sessions->lockRefresh($id, $hash);
            if ($session === null || $this->isExpired($session)) {
                return true; // Already revoked or expired.
            }
            if ($this->bearerBelongsToOtherSession($session, $access)) {
                return false;
            }

            $this->sessions->revoke($session['id']);
            return true;
        });
    }

    /** Either the whole session or this refresh token has passed its deadline. */
    private function isExpired(array $session): bool
    {
        $now = $this->sessions->now();

        return $this->utc($session['expires_at']) <= $now || $this->utc($session['refresh_expires_at']) <= $now;
    }

    /** A consumed cookie no longer proves the current session, so only a fresh one is compared. */
    private function bearerBelongsToOtherSession(array $session, #[SensitiveParameter] ?string $access): bool
    {
        if ($access === null || $session['consumed_at'] !== null) {
            return false;
        }
        $bearer = $this->sessions->activeAccess(TokenPair::digest($access));

        return $bearer !== null && $bearer['id'] !== $session['id'];
    }

    /** DB timestamps are stored as UTC without a zone suffix. */
    private function utc(string $timestamp): DateTimeImmutable
    {
        return new DateTimeImmutable($timestamp, new DateTimeZone('UTC'));
    }
}
