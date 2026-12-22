<?php
declare(strict_types=1);

namespace Library\Books;

/** Allowed values of the sortDirection query parameter. */
enum SortDirection: string
{
    case Asc = 'asc';
    case Desc = 'desc';
}
