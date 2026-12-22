<?php
declare(strict_types=1);

namespace Library\Auth;

use DateTimeImmutable;
use Library\Configuration\Options\TokenOptions;
use SensitiveParameter;
use SensitiveParameterValue;

/** Only the HTTP boundary should unwrap these values after a successful commit. */
final readonly class TokenPair
{
    private SensitiveParameterValue $access;
    private SensitiveParameterValue $refresh;
    public DateTimeImmutable $accessExpiresAt;

    public function __construct(
        TokenOptions $options,
        public DateTimeImmutable $issuedAt,
        public DateTimeImmutable $sessionExpiresAt
    ) {
        $this->access = new SensitiveParameterValue(bin2hex(random_bytes($options->tokenLengthBytes)));
        $this->refresh = new SensitiveParameterValue(bin2hex(random_bytes($options->tokenLengthBytes)));
        $this->accessExpiresAt = min(
            $issuedAt->modify("+{$options->accessTokenTtlSeconds} seconds"),
            $sessionExpiresAt
        );
    }

    public function access(): string
    {
        return $this->access->getValue();
    }

    public function refresh(): string
    {
        return $this->refresh->getValue();
    }

    /**
     * Whole seconds from issuance (DB clock) to the deadline, rounded down (SECURITY.md);
     * used for expiresIn and cookie Max-Age.
     */
    public function secondsUntil(DateTimeImmutable $deadline): int
    {
        $seconds = $deadline->getTimestamp() - $this->issuedAt->getTimestamp();
        // Borrow one second when the deadline's fraction is smaller, e.g. 08:00:00.0 - 07:59:59.9 = 0 s.
        if ((int) $deadline->format('u') < (int) $this->issuedAt->format('u')) {
            --$seconds;
        }

        return max(0, $seconds);
    }

    /** Hash the exact hex representation sent to the client. */
    public static function digest(#[SensitiveParameter] string $token): string
    {
        return hash('sha256', $token, true);
    }
}
