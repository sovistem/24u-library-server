<?php
declare(strict_types=1);

namespace Library\OpenApi;

use Library\Books\CatalogSort;
use Library\Books\SortDirection;
use OpenApi\Spec\Parameter\Query;
use OpenApi\Spec\Schema;

/**
 * OpenAPI-only holder: filter and sort parameters shared by the list, print and export endpoints.
 * Operations reference them as '#/components/parameters/Catalog...'.
 */
#[Query(component: 'CatalogSearch', name: 'search', schema: new Schema(type: 'string', maxLength: 255))]
#[Query(component: 'CatalogSortBy', name: 'sortBy', schema: new Schema(
    type: 'string', enum: [CatalogSort::class], default: CatalogSort::Title->value
))]
#[Query(component: 'CatalogSortDirection', name: 'sortDirection', schema: new Schema(
    type: 'string', enum: [SortDirection::class], default: SortDirection::Asc->value
))]
final class CatalogParameters
{
}
