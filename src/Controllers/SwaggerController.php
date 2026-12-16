<?php
declare(strict_types=1);

namespace Library\Controllers;

use Composer\InstalledVersions;
use Library\OpenApi\OpenApiDocumentGenerator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\StreamFactory;

/** Serve the specification and only the local files used by Swagger UI. */
final readonly class SwaggerController
{
    public function __construct(
        private OpenApiDocumentGenerator $generator,
        private StreamFactory $streams
    ) {
    }

    /** Generate the current API contract only when the document is requested. */
    public function document(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $response->getBody()->write($this->generator->generate());

        return $response->withHeader('Content-Type', 'application/json');
    }

    /** Load the UI shell from outside the public document root. */
    public function index(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $path = dirname(__DIR__, 2) . '/resources/swagger/index.html';

        return $response->withBody($this->streams->createStreamFromFile($path))
            ->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    /** Stream the stylesheet shipped with the locked Composer package. */
    public function stylesheet(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->asset($response, 'swagger-ui.css', 'text/css');
    }

    /** Stream the browser bundle without loading it into a PHP string. */
    public function javascript(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        return $this->asset($response, 'swagger-ui-bundle.js', 'text/javascript');
    }

    /** Only controller constants supply filenames, never request parameters. */
    private function asset(ResponseInterface $response, string $filename, string $contentType): ResponseInterface
    {
        $path = InstalledVersions::getInstallPath('swagger-api/swagger-ui') . '/dist/' . $filename;

        return $response->withBody($this->streams->createStreamFromFile($path))
            ->withHeader('Content-Type', $contentType);
    }
}
