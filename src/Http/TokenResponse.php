<?php
declare(strict_types=1);

namespace Library\Http;

use Library\Auth\TokenPair;
use Library\Configuration\Options\LoginOptions;
use OpenApi\Spec\Property;
use OpenApi\Spec\Schema;
use Psr\Http\Message\ResponseInterface;
use SensitiveParameter;

/** Keep the refresh secret in the cookie and the access token in the response body. */
#[Schema(
    schema: 'TokenResponse',
    type: 'object',
    required: ['accessToken', 'expiresIn'],
    properties: [
        new Property(property: 'accessToken', schema: new Schema(type: 'string', pattern: '^[0-9a-f]{64}$')),
        new Property(property: 'expiresIn', schema: new Schema(type: 'integer', minimum: 0, maximum: 900)),
    ]
)]
final class TokenResponse
{
    public static function write(ResponseInterface $response, TokenPair $pair, LoginOptions $options): ResponseInterface
    {
        $maxAge = $pair->remainingSeconds($pair->sessionExpiresAt);
        $expiresIn = $pair->remainingSeconds($pair->accessExpiresAt);
        $response->getBody()->write(json_encode([
            'accessToken' => $pair->access(),
            'expiresIn' => $expiresIn,
        ], JSON_THROW_ON_ERROR));

        return $response->withHeader('Content-Type', 'application/json')
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('Set-Cookie', self::cookie($options, $pair->refresh(), $maxAge));
    }

    public static function clear(ResponseInterface $response, LoginOptions $options): ResponseInterface
    {
        return $response->withStatus(204)
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('Set-Cookie', self::cookie($options, '', 0));
    }

    private static function cookie(LoginOptions $options, #[SensitiveParameter] string $value, int $maxAge): string
    {
        return $options->refreshTokenName . '=' . $value
            . "; Path=/api/auth; Max-Age=$maxAge; HttpOnly; SameSite=Lax"
            . ($options->secure ? '; Secure' : '');
    }
}
