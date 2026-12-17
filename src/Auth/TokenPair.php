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
    private int $issuedAtNs;
    public DateTimeImmutable $accessExpiresAt;

    public function __construct(
        TokenOptions $options,
        public DateTimeImmutable $issuedAt,
        public DateTimeImmutable $sessionExpiresAt
    ) {
        $this->issuedAtNs = hrtime(true);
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

    /** Count whole seconds from the DB-issued lifetime without relying on the PHP wall clock. */
    public function remainingSeconds(DateTimeImmutable $deadline): int
    {
        $elapsed = (hrtime(true) - $this->issuedAtNs) / 1_000_000_000;
        $lifetime = (float) $deadline->format('U.u') - (float) $this->issuedAt->format('U.u');

        return max(0, (int) ($lifetime - $elapsed));
    }

    /** Hash the exact hex representation sent to the client. */
    public static function digest(#[SensitiveParameter] string $token): string
    {
        return hash('sha256', $token, true);
    }
}
