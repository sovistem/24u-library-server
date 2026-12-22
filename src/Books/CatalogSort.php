<?php
declare(strict_types=1);

namespace Library\Books;

/** Allowed values of the sortBy query parameter; the OpenAPI document reads the same cases. */
enum CatalogSort: string
{
    case Title = 'title';
    case Author = 'author';
    case PublicationYear = 'publicationYear';
}
