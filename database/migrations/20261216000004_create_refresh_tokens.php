<?php
declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class CreateRefreshTokens extends AbstractMigration
{
    public function up(): void
    {
        $this->execute(<<<'SQL'
            CREATE TABLE refresh_tokens (
                id UUID NOT NULL PRIMARY KEY,
                session_id UUID NOT NULL,
                token_hash BINARY(32) NOT NULL,
                created_at DATETIME(6) NOT NULL,
                expires_at DATETIME(6) NOT NULL,
                consumed_at DATETIME(6) NULL,
                UNIQUE KEY uq_refresh_tokens_token_hash (token_hash),
                KEY ix_refresh_tokens_session_id (session_id),
                CONSTRAINT fk_refresh_tokens_auth_sessions FOREIGN KEY (session_id)
                    REFERENCES auth_sessions (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_as_ci
            SQL);
    }

    public function down(): void
    {
        $this->execute('DROP TABLE refresh_tokens');
    }
}
