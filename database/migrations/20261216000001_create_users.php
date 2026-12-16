<?php
declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class CreateUsers extends AbstractMigration
{
    public function up(): void
    {
        $this->execute(<<<'SQL'
            CREATE TABLE users (
                id UUID NOT NULL PRIMARY KEY,
                username VARCHAR(100) NOT NULL,
                given_names VARCHAR(255) NOT NULL,
                family_name VARCHAR(255) NOT NULL,
                created_at DATETIME(6) NOT NULL,
                updated_at DATETIME(6) NOT NULL,
                UNIQUE KEY uq_users_username (username)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_as_ci
            SQL);
    }

    public function down(): void
    {
        $this->execute('DROP TABLE users');
    }
}
