<?php
declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class CreateAuthSessions extends AbstractMigration
{
    public function up(): void
    {
        $this->execute(<<<'SQL'
            CREATE TABLE auth_sessions (
                id UUID NOT NULL PRIMARY KEY,
                user_id UUID NOT NULL,
                access_token_hash BINARY(32) NOT NULL,
                access_token_expires_at DATETIME(6) NOT NULL,
                created_at DATETIME(6) NOT NULL,
                expires_at DATETIME(6) NOT NULL,
                revoked_at DATETIME(6) NULL,
                UNIQUE KEY uq_auth_sessions_access_token_hash (access_token_hash),
                KEY ix_auth_sessions_user_id (user_id),
                KEY ix_auth_sessions_expires_at (expires_at),
                CONSTRAINT fk_auth_sessions_users FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_as_ci
            SQL);
    }

    public function down(): void
    {
        $this->execute('DROP TABLE auth_sessions');
    }
}
