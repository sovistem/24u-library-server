<?php
declare(strict_types=1);

namespace Library\Configuration\Options;

/** Control access to the OpenAPI document, interactive UI and local assets together. */
final readonly class SwaggerOptions
{
    public function __construct(public bool $enabled)
    {
    }
}
