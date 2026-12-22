<?php
declare(strict_types=1);

namespace Library\Books;

use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PDOException;
use PDOStatement;
use Library\Database\MariaDbError;

final readonly class CatalogRepository
{
    /** Unique key name defined in database/migrations/20261216000005_create_books.php. */
    private const string IDENTITY_KEY = 'uq_books_identity';

    private const string LIST_COLUMNS = 'id, title, author_given_names, author_family_name, publication_year, rating';

    public function __construct(private PDO $db)
    {
    }

    public function totalBooks(): int
    {
        return (int) $this->db->query('SELECT COUNT(*) FROM books')->fetchColumn();
    }

    public function page(CatalogQuery $query): array
    {
        $total = $this->count($query->search);
        $offset = ($query->page - 1) * $query->pageSize;
        $rows = $this->select(self::LIST_COLUMNS, $query, ' LIMIT ? OFFSET ?', [$query->pageSize, $offset]);

        return ['items' => array_map($this->listItem(...), $rows), 'pagination' => [
            'page' => $query->page,
            'pageSize' => $query->pageSize,
            'totalItems' => $total,
            'totalPages' => (int) ceil($total / $query->pageSize),
        ]];
    }

    public function forPrint(CatalogQuery $query): array
    {
        return array_map($this->listItem(...), $this->select(self::LIST_COLUMNS, $query));
    }

    public function count(string $search): int
    {
        [$where, $values] = $this->filter($search);
        $count = $this->db->prepare("SELECT COUNT(*) FROM books $where");
        $count->execute($values);

        return (int) $count->fetchColumn();
    }

    /** Return matching books in catalog order as import items (BookWrite), without IDs and timestamps. */
    public function forExport(CatalogQuery $query): array
    {
        $rows = $this->select(
            'title, author_given_names, author_family_name, publication_year, annotation, rating',
            $query
        );

        return array_map(fn (array $row): array => [
            'title' => $row['title'],
            'author' => $this->author($row),
            'publicationYear' => (int) $row['publication_year'],
            'annotation' => $row['annotation'],
            'rating' => $this->rating($row),
        ], $rows);
    }

    /**
     * Run the shared catalog query: search filter, then allowlisted order with ID as a tie-breaker.
     *
     * @param string $columns Constant column list from this class, never request input.
     */
    private function select(string $columns, CatalogQuery $query, string $suffix = '', array $extraValues = []): array
    {
        [$where, $values] = $this->filter($query->search);
        $statement = $this->db->prepare(
            "SELECT $columns FROM books $where ORDER BY {$this->orderBy($query)}, id ASC$suffix"
        );
        $statement->execute([...$values, ...$extraValues]);

        return $statement->fetchAll();
    }

    /** Sort columns come from an allowlist only; ID keeps equal values in a stable order. */
    private function orderBy(CatalogQuery $query): string
    {
        $direction = match ($query->sortDirection) {
            SortDirection::Asc => 'ASC',
            SortDirection::Desc => 'DESC',
        };

        // A new CatalogSort case without a branch here fails loudly (UnhandledMatchError), never silently.
        return match ($query->sortBy) {
            CatalogSort::Title => "title $direction",
            CatalogSort::Author => "author_family_name $direction, author_given_names $direction",
            CatalogSort::PublicationYear => "publication_year $direction",
        };
    }

    public function findById(string $id, bool $forUpdate = false): ?array
    {
        $sql = <<<'SQL'
            SELECT id, title, author_given_names, author_family_name, publication_year, rating,
                   annotation, created_at, updated_at
            FROM books WHERE id = ?
            SQL;
        $statement = $this->db->prepare($forUpdate ? $sql . ' FOR UPDATE' : $sql);
        $statement->execute([$id]);
        $row = $statement->fetch();
        if ($row === false) {
            return null;
        }

        return $this->detail($row);
    }

    /** Let the unique index arbitrate competing writes and return the actual stored values. */
    public function insert(string $id, BookWrite $book): array
    {
        $statement = $this->db->prepare(<<<'SQL'
            INSERT INTO books (id, title, author_given_names, author_family_name, publication_year,
                               annotation, rating, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))
            RETURNING id, title, author_given_names, author_family_name, publication_year,
                      annotation, rating, created_at, updated_at
            SQL);
        $this->executeWrite($statement, [
            $id, $book->title, $book->authorGivenNames, $book->authorFamilyName,
            $book->publicationYear, $book->annotation, $book->rating,
        ]);

        return $this->detail($statement->fetch());
    }

    public function update(string $id, BookWrite $book): void
    {
        $statement = $this->db->prepare(<<<'SQL'
            UPDATE books
            SET title = ?, author_given_names = ?, author_family_name = ?, publication_year = ?,
                annotation = ?, rating = ?, updated_at = UTC_TIMESTAMP(6)
            WHERE id = ?
            SQL);
        $this->executeWrite($statement, [
            $book->title, $book->authorGivenNames, $book->authorFamilyName,
            $book->publicationYear, $book->annotation, $book->rating, $id,
        ]);
    }

    /** A single statement distinguishes the winning delete from a missing or already deleted ID. */
    public function delete(string $id): bool
    {
        $statement = $this->db->prepare('DELETE FROM books WHERE id = ?');
        $statement->execute([$id]);

        return $statement->rowCount() === 1;
    }

    private function executeWrite(PDOStatement $statement, array $values): void
    {
        try {
            $statement->execute($values);
        } catch (PDOException $error) {
            if (MariaDbError::is($error, MariaDbError::DUPLICATE_KEY)
                && str_ends_with($error->errorInfo[2] ?? '', "for key '" . self::IDENTITY_KEY . "'")) {
                throw new DuplicateBookException(previous: $error);
            }
            throw $error;
        }
    }

    private function detail(array $row): array
    {
        return $this->listItem($row) + [
            'annotation' => $row['annotation'],
            'createdAt' => $this->utcTimestamp($row['created_at']),
            'updatedAt' => $this->utcTimestamp($row['updated_at']),
        ];
    }

    private function utcTimestamp(string $value): string
    {
        return (new DateTimeImmutable($value, new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z');
    }

    private function listItem(array $row): array
    {
        return [
            'id' => $row['id'],
            'title' => $row['title'],
            'author' => $this->author($row),
            'publicationYear' => (int) $row['publication_year'],
            'rating' => $this->rating($row),
        ];
    }

    private function author(array $row): array
    {
        return ['givenNames' => $row['author_given_names'], 'familyName' => $row['author_family_name']];
    }

    /** DECIMAL arrives as a string from PDO. */
    private function rating(array $row): ?float
    {
        return $row['rating'] === null ? null : (float) $row['rating'];
    }

    /** Each word must match at least one field. Keep accent folding local to this query. */
    private function filter(string $search): array
    {
        $conditions = [];
        $values = [];
        foreach (preg_split('/\s+/u', $search, flags: PREG_SPLIT_NO_EMPTY) as $word) {
            $pattern = '%' . strtr($word, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            $conditions[] = <<<'SQL'
                (title COLLATE utf8mb4_uca1400_ai_ci LIKE ? ESCAPE '!'
                 OR CONCAT_WS(' ', author_given_names, author_family_name)
                    COLLATE utf8mb4_uca1400_ai_ci LIKE ? ESCAPE '!'
                 OR CAST(publication_year AS CHAR) LIKE ? ESCAPE '!')
                SQL;
            array_push($values, $pattern, $pattern, $pattern);
        }

        return [$conditions ? 'WHERE ' . implode(' AND ', $conditions) : '', $values];
    }
}
