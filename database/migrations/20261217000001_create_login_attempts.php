<?php
declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class CreateLoginAttempts extends AbstractMigration
{
    public function up(): void
    {
        $this->execute(<<<'SQL'
            CREATE TABLE login_attempts (
                id UUID NOT NULL PRIMARY KEY,
                ip_address VARBINARY(16) NOT NULL,
                attempted_at DATETIME(6) NOT NULL,
                KEY ix_login_attempts_ip_time (ip_address, attempted_at),
                KEY ix_login_attempts_time (attempted_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_as_ci
            SQL);
    }

    public function down(): void
    {
        $this->execute('DROP TABLE login_attempts');
    }
}
