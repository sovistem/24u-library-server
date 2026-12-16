<?php
declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class CreateUserCredentials extends AbstractMigration
{
    public function up(): void
    {
        $this->execute(<<<'SQL'
            CREATE TABLE user_credentials (
                user_id UUID NOT NULL PRIMARY KEY,
                password_hash VARCHAR(255) NOT NULL,
                password_changed_at DATETIME(6) NOT NULL,
                CONSTRAINT fk_user_credentials_users FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_as_ci
            SQL);
    }

    public function down(): void
    {
        $this->execute('DROP TABLE user_credentials');
    }
}
