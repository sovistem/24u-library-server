<?php
declare(strict_types=1);

namespace Library\Books;

use PDO;
use PDOException;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use Throwable;

final readonly class BookService
{
    public function __construct(
        private CatalogRepository $catalog,
        private LoggerInterface $logger,
        private PDO $db
    ) {
    }

    public function create(BookWrite $book, string $userId): array
    {
        $id = Uuid::uuid7()->toString();
        $detail = $this->catalog->insert($id, $book);
        $this->logger->info('Book created', ['bookId' => $id, 'userId' => $userId]);

        return $detail;
    }

    /** Keep the comparison, write and returned detail consistent under concurrent edits. */
    public function update(string $id, BookWrite $book, string $userId): ?array
    {
        $this->db->beginTransaction();
        try {
            $detail = $this->catalog->findById($id, forUpdate: true);
            $changed = $detail !== null && !$book->matches($detail);
            if ($changed) {
                $this->catalog->update($id, $book);
                $detail = $this->catalog->findById($id);
            }
            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }

        if ($changed) {
            $this->logger->info('Book updated', ['bookId' => $id, 'userId' => $userId]);
        }

        return $detail;
    }

    public function delete(string $id, string $userId): bool
    {
        if (!$this->catalog->delete($id)) {
            return false;
        }

        $this->logger->info('Book deleted', ['bookId' => $id, 'userId' => $userId]);

        return true;
    }

    /** Validate before entering the transaction and report only committed writes. */
    public function import(ValidatedBookImport $batch, string $userId): array
    {
        $imported = 0;
        $duplicates = 0;
        $this->db->beginTransaction();
        try {
            foreach ($batch->books as $book) {
                try {
                    $this->catalog->insert(Uuid::uuid7()->toString(), $book);
                    ++$imported;
                } catch (DuplicateBookException) {
                    ++$duplicates;
                }
            }
            $this->db->commit();
        } catch (Throwable $error) {
            // InnoDB may already have rolled back the victim of a deadlock.
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            if ($error instanceof PDOException && ($error->errorInfo[1] ?? null) === 1213) {
                throw new ImportDeadlockException(previous: $error);
            }
            throw $error;
        }

        $counts = [
            'totalItems' => $batch->totalItems(),
            'importedItems' => $imported,
            'duplicateItems' => $duplicates,
            'invalidItems' => count($batch->errors),
        ];
        $this->logger->info('Book import completed', ['userId' => $userId] + $counts);

        return $counts + ['errors' => $batch->errors];
    }
}
