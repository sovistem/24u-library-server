<?php
declare(strict_types=1);

namespace Library\Tests\Support;

use PHPUnit\Framework\Assert;
use Ramsey\Uuid\Rfc4122\FieldsInterface;
use Ramsey\Uuid\Uuid;

/** Shared assertion for IDs that the data model requires to be UUID v7. */
final class UuidAssertions
{
    /** Uuid::fromString() returns a lazy wrapper, so check the RFC 4122 version field instead of the class. */
    public static function assertVersion7(string $id): void
    {
        $fields = Uuid::fromString($id)->getFields();
        if (!$fields instanceof FieldsInterface) {
            Assert::fail("$id is not an RFC 4122 UUID.");
        }
        Assert::assertSame(7, $fields->getVersion());
    }
}
