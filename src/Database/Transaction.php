<?php
declare(strict_types=1);

namespace Library\Database;

use PDO;
use SensitiveParameter;
use Throwable;

/** Run a callback in one database transaction; commit on success, roll back on any error. */
final readonly class Transaction
{
    public function __construct(private PDO $db)
    {
    }

    /**
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    public function run(#[SensitiveParameter] callable $operation): mixed
    {
        $this->db->beginTransaction();
        try {
            $result = $operation();
            $this->db->commit();

            return $result;
        } catch (Throwable $error) {
            // InnoDB may already have rolled back, e.g. the victim of a deadlock.
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
    }
}
