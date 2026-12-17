<?php
declare(strict_types=1);

namespace Library\OpenApi;

use Library\Configuration\Options\AppOptions;
use Library\Configuration\Options\LoginOptions;
use OpenApi\Builder;
use OpenApi\Spec\Info;
use OpenApi\Spec\Security\Scheme;
use OpenApi\Specification;
use RuntimeException;

/** Build the document on demand from application metadata and PHP attributes. */
final readonly class OpenApiDocumentGenerator
{
    public function __construct(private AppOptions $app, private LoginOptions $login)
    {
    }

    /** @throws RuntimeException If the API specification fails validation. */
    public function generate(): string
    {
        $info = new Info(
            title: $this->app->name . ' API',
            version: $this->app->version,
            description: 'REST API for managing a book catalog.'
        );

        $refreshCookie = new Scheme(
            component: 'refreshCookie',
            type: 'apiKey',
            in: 'cookie',
            name: $this->login->refreshTokenName
        );

        $result = (new Builder())
            ->setVersion('3.1.0')
            ->addSource(dirname(__DIR__))
            ->withSpecification(static fn (Specification $spec) => $spec->add($info, $refreshCookie))
            ->build();

        if (!$result->isValid()) {
            throw new RuntimeException('OpenAPI document validation failed.');
        }

        return $result->toJson();
    }
}
