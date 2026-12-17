<?php
declare(strict_types=1);

namespace Library\Books;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

final readonly class CatalogRepository
{
    public function __construct(private PDO $db)
    {
    }

    public function page(CatalogQuery $query): array
    {
        [$where, $values] = $this->filter($query->search);
        $count = $this->db->prepare("SELECT COUNT(*) FROM books $where");
        $count->execute($values);
        $total = (int) $count->fetchColumn();

        return ['items' => $this->items($query, $where, $values, paginate: true), 'pagination' => [
            'page' => $query->page,
            'pageSize' => $query->pageSize,
            'totalItems' => $total,
            'totalPages' => (int) ceil($total / $query->pageSize),
        ]];
    }

    public function forPrint(CatalogQuery $query): array
    {
        [$where, $values] = $this->filter($query->search);

        return $this->items($query, $where, $values, paginate: false);
    }

    private function items(CatalogQuery $query, string $where, array $values, bool $paginate): array
    {
        $direction = $query->sortDirection === 'desc' ? 'DESC' : 'ASC';
        $order = match ($query->sortBy) {
            'title' => "title $direction",
            'author' => "author_family_name $direction, author_given_names $direction",
            'publicationYear' => "publication_year $direction",
        };
        $sql = <<<SQL
            SELECT id, title, author_given_names, author_family_name, publication_year, rating
            FROM books $where ORDER BY $order, id ASC
            SQL;
        if ($paginate) {
            $sql .= ' LIMIT ? OFFSET ?';
            $values[] = $query->pageSize;
            $values[] = ($query->page - 1) * $query->pageSize;
        }

        $rows = $this->db->prepare($sql);
        $rows->execute($values);
        $items = [];
        foreach ($rows as $row) {
            $items[] = $this->listItem($row);
        }

        return $items;
    }

    public function findById(string $id): ?array
    {
        $statement = $this->db->prepare(<<<'SQL'
            SELECT id, title, author_given_names, author_family_name, publication_year, rating,
                   annotation, created_at, updated_at
            FROM books WHERE id = ?
            SQL);
        $statement->execute([$id]);
        $row = $statement->fetch();
        if ($row === false) {
            return null;
        }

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
            'author' => ['givenNames' => $row['author_given_names'], 'familyName' => $row['author_family_name']],
            'publicationYear' => (int) $row['publication_year'],
            'rating' => $row['rating'] === null ? null : (float) $row['rating'],
        ];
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
