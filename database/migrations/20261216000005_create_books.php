<?php
declare(strict_types=1);

use Phinx\Migration\AbstractMigration;

final class CreateBooks extends AbstractMigration
{
    public function up(): void
    {
        $this->execute(<<<'SQL'
            CREATE TABLE books (
                id UUID NOT NULL PRIMARY KEY,
                title VARCHAR(255) NOT NULL,
                author_given_names VARCHAR(255) NOT NULL DEFAULT '',
                author_family_name VARCHAR(255) NOT NULL,
                publication_year SMALLINT UNSIGNED NOT NULL,
                annotation TEXT NULL,
                rating DECIMAL(2,1) NULL DEFAULT NULL,
                created_at DATETIME(6) NOT NULL,
                updated_at DATETIME(6) NOT NULL,
                UNIQUE KEY uq_books_identity (title, author_given_names, author_family_name, publication_year),
                CONSTRAINT ck_books_publication_year CHECK (publication_year >= 1),
                CONSTRAINT ck_books_rating CHECK (
                    rating IS NULL OR (rating BETWEEN 0.5 AND 5.0 AND MOD(rating * 2, 1) = 0)
                )
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_uca1400_as_ci
            SQL);
    }

    public function down(): void
    {
        $this->execute('DROP TABLE books');
    }
}
