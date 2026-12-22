<?php
declare(strict_types=1);

namespace Library\Configuration;

use Dotenv\Dotenv;
use Dotenv\Exception\ExceptionInterface as DotenvException;
use Library\Configuration\Options\AdminOptions;
use Library\Configuration\Options\AppOptions;
use Library\Configuration\Options\CorsOptions;
use Library\Configuration\Options\DatabaseOptions;
use Library\Configuration\Options\ImportOptions;
use Library\Configuration\Options\LoggingOptions;
use Library\Configuration\Options\LoginOptions;
use Library\Configuration\Options\SwaggerOptions;
use Library\Configuration\Options\TokenOptions;
use SensitiveParameter;
use stdClass;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;

/** Load application settings without modifying the process environment. */
final class ConfigurationLoader
{
    /**
     * @param array<string, string>|null $runtimeVariables Supply an isolated environment for tests.
     */
    public function __construct(
        private readonly string $projectRoot,
        #[SensitiveParameter] private readonly ?array $runtimeVariables = null
    ) {
    }

    /**
     * Build typed options from YAML, local dotenv values and runtime overrides.
     *
     * @throws ConfigurationException If a required setting is missing or invalid.
     */
    public function load(): Configuration
    {
        [$local, $environment, $settings] = $this->readSources();
        $local = $this->applyIdeOverrides($environment, $local);

        $origin = $this->environmentValue('AUTH_TRUSTED_ORIGIN', $local);

        return new Configuration(
            environment: $environment,
            app: new AppOptions(
                name: $this->required($settings, 'app.name', 'string'),
                debug: $this->required($settings, 'app.debug', 'bool'),
                timezone: $this->required($settings, 'app.timezone', 'string'),
                version: $this->required($settings, 'app.version', 'string')
            ),
            database: $this->createDatabaseOptions($settings, $local),
            tokens: new TokenOptions(
                tokenLengthBytes: $this->required($settings, 'auth.tokens.tokenLengthBytes', 'int'),
                accessTokenTtlSeconds: $this->required($settings, 'auth.tokens.accessTokenTtlSeconds', 'int'),
                sessionTtlSeconds: $this->required($settings, 'auth.tokens.sessionTtlSeconds', 'int')
            ),
            import: new ImportOptions(
                maxFileSizeBytes: $this->required($settings, 'import.maxFileSizeBytes', 'int'),
                maxItems: $this->required($settings, 'import.maxItems', 'int')
            ),
            login: new LoginOptions(
                environment: $environment,
                trustedOrigins: $origin === null || $origin === ''
                    ? $this->required($settings, 'auth.csrf.trustedOrigins', 'array') : [$origin],
                refreshTokenName: $this->required($settings, 'auth.cookies.refreshTokenName', 'string'),
                secure: $this->required($settings, 'auth.cookies.secure', 'bool'),
                maxAttempts: $this->required($settings, 'auth.rateLimit.maxAttempts', 'int'),
                windowSeconds: $this->required($settings, 'auth.rateLimit.windowSeconds', 'int'),
                httpOnly: $this->required($settings, 'auth.cookies.httpOnly', 'bool'),
                sameSite: $this->required($settings, 'auth.cookies.sameSite', 'string')
            ),
            swagger: new SwaggerOptions(
                enabled: $this->required($settings, 'swagger.enabled', 'bool')
            ),
            logging: $this->createLoggingOptions($settings),
            cors: new CorsOptions(
                enabled: $this->required($settings, 'cors.enabled', 'bool'),
                allowedOrigins: $this->required($settings, 'cors.allowedOrigins', 'array'),
                allowedMethods: $this->required($settings, 'cors.allowedMethods', 'array'),
                allowedHeaders: $this->required($settings, 'cors.allowedHeaders', 'array'),
                exposedHeaders: $this->required($settings, 'cors.exposedHeaders', 'array'),
                allowCredentials: $this->required($settings, 'cors.allowCredentials', 'bool'),
                maxAge: $this->required($settings, 'cors.maxAge', 'int')
            )
        );
    }

    /** Only require file settings when the rotating file output is selected. */
    private function createLoggingOptions(#[SensitiveParameter] array $settings): LoggingOptions
    {
        $output = $this->required($settings, 'logging.output', 'string');

        return new LoggingOptions(
            channel: $this->required($settings, 'logging.channel', 'string'),
            level: $this->required($settings, 'logging.level', 'string'),
            output: $output,
            format: $this->required($settings, 'logging.format', 'string'),
            projectRoot: $this->projectRoot,
            filePath: $output === 'file' ? $this->required($settings, 'logging.file.path', 'string') : null,
            maxFiles: $output === 'file' ? $this->required($settings, 'logging.file.maxFiles', 'int') : null,
            requestEnabled: $this->required($settings, 'logging.request.enabled', 'bool'),
            includeDuration: $this->required($settings, 'logging.request.includeDuration', 'bool'),
            includeRequestId: $this->required($settings, 'logging.request.includeRequestId', 'bool')
        );
    }

    /** The database name and credentials come exclusively from the runtime environment or local dotenv file. */
    private function createDatabaseOptions(
        #[SensitiveParameter] array $settings,
        #[SensitiveParameter] array $local
    ): DatabaseOptions
    {
        $host = $this->environmentValue('DB_HOST', $local);
        $name = $this->environmentValue('DB_NAME', $local);
        $port = $this->environmentValue('DB_PORT', $local);
        $username = $this->environmentValue('DB_USERNAME', $local);
        $password = $this->environmentValue('DB_PASSWORD', $local);

        if ($port !== null && !ctype_digit($port)) {
            throw new ConfigurationException('DB_PORT must contain only decimal digits.');
        }

        return new DatabaseOptions(
            driver: $this->required($settings, 'database.driver', 'string'),
            host: $host ?? $this->required($settings, 'database.host', 'string'),
            port: $port === null ? $this->required($settings, 'database.port', 'int') : (int) $port,
            name: $name ?? throw new ConfigurationException('DB_NAME is required.'),
            username: $username ?? throw new ConfigurationException('DB_USERNAME is required.'),
            password: $password ?? throw new ConfigurationException('DB_PASSWORD is required.'),
            charset: $this->required($settings, 'database.charset', 'string')
        );
    }

    /**
     * Validate a YAML value before passing it to a typed constructor.
     *
     * @param 'string'|'int'|'bool'|'array' $type
     */
    private function required(#[SensitiveParameter] array $settings, string $path, string $type): string|int|bool|array
    {
        $value = $settings;
        foreach (explode('.', $path) as $key) {
            if (!is_array($value) || !array_key_exists($key, $value)) {
                throw new ConfigurationException("$path is required.");
            }

            $value = $value[$key];
        }

        $valid = match ($type) {
            'string' => is_string($value),
            'int' => is_int($value),
            'bool' => is_bool($value),
            'array' => is_array($value),
        };
        if (!$valid) {
            throw new ConfigurationException("$path must have type $type.");
        }

        return $value;
    }

    /**
     * Read merged YAML only, without database overrides or credentials from the environment.
     *
     * @return array<string, mixed>
     * @throws ConfigurationException If a file or APP_ENV is invalid.
     */
    public function loadSettings(): array
    {
        return $this->readSources()[2];
    }

    /** Keep startup secrets out of the HTTP configuration and DI container. */
    public function loadAdmin(): ?AdminOptions
    {
        [$local, , $settings] = $this->readSources();
        if (!$this->required($settings, 'initialization.admin.enabled', 'bool')) {
            return null;
        }

        return new AdminOptions(
            username: $this->environmentValue('INITIAL_ADMIN_USERNAME', $local)
                ?? $this->required($settings, 'initialization.admin.username', 'string'),
            givenNames: $this->required($settings, 'initialization.admin.givenNames', 'string'),
            familyName: $this->required($settings, 'initialization.admin.familyName', 'string'),
            password: $this->environmentValue('INITIAL_ADMIN_PASSWORD', $local)
        );
    }

    /**
     * Read .env, select the environment from it (or the runtime) and merge the matching YAML files.
     *
     * @return array{0: array<string, string|null>, 1: Environment, 2: array<string, mixed>}
     */
    private function readSources(): array
    {
        $local = $this->loadDotenv();
        $environment = $this->resolveEnvironment($local);

        return [$local, $environment, $this->loadYamlSettings($environment)];
    }

    /**
     * In development, an optional .env.ide points the app at a database reachable from the IDE.
     * It must define the complete connection, so an external address is never mixed with Compose credentials.
     */
    private function applyIdeOverrides(Environment $environment, #[SensitiveParameter] array $local): array
    {
        if ($environment !== Environment::Development || !is_file($this->projectRoot . '/.env.ide')) {
            return $local;
        }

        $ide = $this->loadDotenv('.env.ide');
        foreach (['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USERNAME', 'DB_PASSWORD'] as $name) {
            if (!isset($ide[$name]) || trim($ide[$name]) === '') {
                throw new ConfigurationException("$name is required in .env.ide.");
            }
            $local[$name] = $ide[$name];
        }

        return $local;
    }

    /** An explicitly empty value must reach the parser instead of selecting a fallback. */
    private function resolveEnvironment(#[SensitiveParameter] array $local): Environment
    {
        return Environment::parse($this->environmentValue('APP_ENV', $local));
    }

    /** Merge the selected environment file into the shared YAML defaults. */
    private function loadYamlSettings(Environment $environment): array
    {
        $base = $this->loadYamlFile('appsettings.yaml');
        $overrides = $this->loadYamlFile("appsettings.{$environment->value}.yaml");

        $this->mergeSections($base, $overrides);

        return $this->toArray($base);
    }

    /**
     * @return array<string, string|null> Local values only, without modifying globals.
     */
    private function loadDotenv(string $filename = '.env'): array
    {
        if (!file_exists($this->projectRoot . '/' . $filename)) {
            return [];
        }

        try {
            return Dotenv::createArrayBacked($this->projectRoot, $filename)->load();
        } catch (DotenvException) {
            // Parser exceptions may contain a line with credentials.
            throw new ConfigurationException("Unable to load $filename.");
        }
    }

    /** Read only the requested variable and preserve explicitly empty strings. */
    private function environmentValue(string $name, #[SensitiveParameter] array $local): ?string
    {
        $runtime = $this->runtimeVariables === null
            ? getenv($name)
            : ($this->runtimeVariables[$name] ?? false);

        if ($runtime === false) {
            return $local[$name] ?? null;
        }

        return $runtime;
    }

    /** Preserve YAML mappings as objects so even empty mappings differ from lists. */
    private function loadYamlFile(string $filename): stdClass
    {
        $path = $this->projectRoot . '/config/' . $filename;
        if (!is_file($path) || !is_readable($path)) {
            throw new ConfigurationException("Cannot read $filename.");
        }

        try {
            $settings = Yaml::parseFile($path, Yaml::PARSE_OBJECT_FOR_MAP);
        } catch (ParseException) {
            throw new ConfigurationException("Invalid YAML in $filename.");
        }

        if (!$settings instanceof stdClass) {
            throw new ConfigurationException("$filename must contain a YAML mapping.");
        }

        return $settings;
    }

    /** Merge nested mappings in place and replace lists and scalar values in full. */
    private function mergeSections(stdClass $base, stdClass $overrides): void
    {
        foreach (get_object_vars($overrides) as $key => $value) {
            $current = $base->$key ?? null;

            if ($current instanceof stdClass && $value instanceof stdClass) {
                $this->mergeSections($current, $value);
            } else {
                $base->$key = $value;
            }
        }
    }

    /** Convert mappings to associative arrays, including any nested inside lists. */
    private function toArray(stdClass|array $settings): array
    {
        $result = [];
        foreach ($settings as $key => $value) {
            $result[$key] = is_array($value) || $value instanceof stdClass
                ? $this->toArray($value)
                : $value;
        }

        return $result;
    }
}
