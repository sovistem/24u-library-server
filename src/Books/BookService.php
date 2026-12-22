<?php
declare(strict_types=1);

namespace Library\Books;

use Library\Database\MariaDbError;
use Library\Database\Transaction;
use PDOException;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;

final readonly class BookService
{
    public function __construct(
        private CatalogRepository $catalog,
        private LoggerInterface $logger,
        private Transaction $transaction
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
        $changed = false;
        $detail = $this->transaction->run(function () use ($id, $book, &$changed): ?array {
            $detail = $this->catalog->findById($id, forUpdate: true);
            if ($detail === null || $book->matches($detail)) {
                return $detail;
            }
            $this->catalog->update($id, $book);
            $changed = true;

            return $this->catalog->findById($id);
        });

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
        try {
            $this->transaction->run(function () use ($batch, &$imported, &$duplicates): void {
                foreach ($batch->books as $book) {
                    try {
                        $this->catalog->insert(Uuid::uuid7()->toString(), $book);
                        ++$imported;
                    } catch (DuplicateBookException) {
                        ++$duplicates;
                    }
                }
            });
        } catch (PDOException $error) {
            if (MariaDbError::is($error, MariaDbError::DEADLOCK)) {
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
