<?php
declare(strict_types=1);

namespace Library\Tests\Unit\Configuration;

use Library\Configuration\ConfigurationException;
use Library\Configuration\ConfigurationLoader;
use Library\Configuration\Environment;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/** Exercise the file parsers without using the developer's configuration or credentials. */
final class ConfigurationLoaderTest extends TestCase
{
    private string $root;

    /** Give each test a private project directory with distinguishable environment files. */
    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/library-config-' . bin2hex(random_bytes(8));
        mkdir($this->root . '/config', 0700, true);
        file_put_contents($this->root . '/config/appsettings.yaml', 'app: {name: Library}');

        foreach (['production', 'development', 'testing'] as $environment) {
            file_put_contents(
                $this->root . "/config/appsettings.$environment.yaml",
                "selected: $environment"
            );
        }
    }

    /** Remove only the temporary files created for this test. */
    protected function tearDown(): void
    {
        foreach (glob($this->root . '/config/*.yaml') as $file) {
            unlink($file);
        }

        foreach (['.env', '.env.ide'] as $name) {
            if (is_file($this->root . '/' . $name)) {
                unlink($this->root . '/' . $name);
            }
        }

        rmdir($this->root . '/config');
        rmdir($this->root);
    }

    /** A deployment can omit .env and rely on production defaults. */
    public function testMissingDotenvDefaultsToProduction(): void
    {
        $settings = (new ConfigurationLoader($this->root, []))->loadSettings();

        self::assertSame('production', $settings['selected']);
        self::assertSame('Library', $settings['app']['name']);
    }

    /** Loading local values must not publish credentials or change global variables. */
    public function testDotenvSelectsEnvironmentWithoutGlobalSideEffects(): void
    {
        $marker = 'LIBRARY_TEST_' . bin2hex(random_bytes(8));
        file_put_contents($this->root . '/.env', "APP_ENV=\"development\"\nDB_PASSWORD=synthetic\n$marker=local");

        $settings = (new ConfigurationLoader($this->root, []))->loadSettings();

        self::assertSame('development', $settings['selected']);
        self::assertArrayNotHasKey('DB_PASSWORD', $settings);
        self::assertFalse(array_key_exists($marker, $_ENV));
        self::assertFalse(array_key_exists($marker, $_SERVER));
        self::assertFalse(getenv($marker));
    }

    /** A deployment must be able to override a local development environment. */
    public function testRuntimeEnvironmentWinsOverDotenv(): void
    {
        file_put_contents($this->root . '/.env', 'APP_ENV=development');
        $loader = new ConfigurationLoader($this->root, ['APP_ENV' => 'testing']);

        self::assertSame('testing', $loader->loadSettings()['selected']);
    }

    /** Empty runtime values must not silently fall back to a valid local value. */
    public function testEmptyRuntimeEnvironmentIsRejected(): void
    {
        file_put_contents($this->root . '/.env', 'APP_ENV=development');
        $loader = new ConfigurationLoader($this->root, ['APP_ENV' => '']);

        $this->expectException(ConfigurationException::class);
        $loader->loadSettings();
    }

    /** Preserve nested defaults while accepting false, zero, null and shorter lists. */
    public function testNestedOverridesReplaceOnlySpecifiedSettings(): void
    {
        file_put_contents($this->root . '/config/appsettings.yaml', <<<'YAML'
            logging:
              request: {enabled: true, duration: true}
              level: info
            cors:
              origins: [first, second]
              headers: [Authorization]
              maxAge: 600
            YAML);
        file_put_contents($this->root . '/config/appsettings.production.yaml', <<<'YAML'
            logging:
              request: {enabled: false}
              level: null
            cors:
              origins: [third]
              headers: []
              maxAge: 0
            extra: [{name: example}]
            YAML);

        $settings = (new ConfigurationLoader($this->root, []))->loadSettings();

        self::assertSame(['enabled' => false, 'duration' => true], $settings['logging']['request']);
        self::assertNull($settings['logging']['level']);
        self::assertSame(['third'], $settings['cors']['origins']);
        self::assertSame([], $settings['cors']['headers']);
        self::assertSame(0, $settings['cors']['maxAge']);
        self::assertSame([['name' => 'example']], $settings['extra']);
    }

    /** An empty mapping contributes no overrides and preserves the entire section. */
    public function testEmptySectionKeepsInheritedSettings(): void
    {
        file_put_contents($this->root . '/config/appsettings.testing.yaml', 'app: {}');
        $loader = new ConfigurationLoader($this->root, ['APP_ENV' => 'testing']);

        self::assertSame(['app' => ['name' => 'Library']], $loader->loadSettings());
    }

    /** Both the base and selected environment file must be present. */
    #[DataProvider('requiredFiles')]
    public function testMissingFileIsRejected(string $filename): void
    {
        unlink($this->root . '/config/' . $filename);

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage($filename);
        (new ConfigurationLoader($this->root, []))->loadSettings();
    }

    /** Production is selected when both environment sources omit APP_ENV. */
    public static function requiredFiles(): iterable
    {
        yield 'base' => ['appsettings.yaml'];
        yield 'production' => ['appsettings.production.yaml'];
    }

    /** Parser diagnostics must identify the file without including input or chained exceptions. */
    #[DataProvider('invalidFiles')]
    public function testInvalidFilesFailSafely(string $file, string $contents): void
    {
        file_put_contents($this->root . '/' . $file, $contents);

        try {
            (new ConfigurationLoader($this->root, []))->loadSettings();
            self::fail('Expected invalid configuration to be rejected.');
        } catch (ConfigurationException $exception) {
            self::assertStringContainsString(basename($file), $exception->getMessage());
            self::assertStringNotContainsString('synthetic', $exception->getMessage());
            self::assertNull($exception->getPrevious());
        }
    }

    /** Cover malformed files and valid YAML documents with invalid root types. */
    public static function invalidFiles(): iterable
    {
        yield 'dotenv syntax' => ['.env', 'DB_PASSWORD="synthetic'];
        yield 'base syntax' => ['config/appsettings.yaml', 'app: [synthetic'];
        yield 'override syntax' => ['config/appsettings.production.yaml', 'app: [synthetic'];
        yield 'list' => ['config/appsettings.yaml', '[synthetic]'];
        yield 'scalar' => ['config/appsettings.yaml', 'synthetic'];
        yield 'empty file' => ['config/appsettings.yaml', ''];
    }

    /** Use the project's YAML files with isolated environment values and no real credentials. */
    private function copyProjectSettings(): void
    {
        $source = dirname(__DIR__, 3) . '/config/';
        $files = ['appsettings.yaml'];
        foreach (Environment::cases() as $environment) {
            $files[] = "appsettings.{$environment->value}.yaml";
        }

        foreach ($files as $filename) {
            if (!copy($source . $filename, $this->root . '/config/' . $filename)) {
                self::fail("Cannot prepare $filename for the test.");
            }
        }
    }

    /** The template supplies the database name while YAML controls the host and port. */
    #[DataProvider('projectEnvironments')]
    public function testTemplateInheritsYamlDefaults(Environment $environment): void
    {
        $this->copyProjectSettings();
        copy(dirname(__DIR__, 3) . '/.env.example', $this->root . '/.env');
        $runtime = ['DB_PASSWORD' => 'synthetic'];
        if ($environment !== Environment::Development) {
            $runtime['APP_ENV'] = $environment->value;
        }

        $loader = new ConfigurationLoader($this->root, $runtime);
        $defaults = $loader->loadSettings()['database'];
        $configuration = $loader->load();

        self::assertSame($environment, $configuration->environment);
        self::assertArrayNotHasKey('name', $defaults);
        self::assertSame('library', $configuration->database->name);
        self::assertSame($defaults['host'], $configuration->database->host);
        self::assertSame($defaults['port'], $configuration->database->port);
        self::assertSame($environment === Environment::Development, $configuration->app->debug);
        self::assertSame($environment === Environment::Development, $configuration->swagger->enabled);
        self::assertSame($environment === Environment::Development, $configuration->cors->enabled);
    }

    /** Keep the local, test and container defaults visible in test failures. */
    public static function projectEnvironments(): iterable
    {
        foreach (Environment::cases() as $environment) {
            yield $environment->value => [$environment];
        }
    }

    /** The example must never supply a working application password. */
    public function testUneditedTemplateRequiresAPassword(): void
    {
        $this->copyProjectSettings();
        copy(dirname(__DIR__, 3) . '/.env.example', $this->root . '/.env');

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('database.password');
        (new ConfigurationLoader($this->root, []))->load();
    }

    /** File paths must resolve from the project root even when the working directory differs. */
    public function testFileLoggingInheritsRotationSettingsFromBaseYaml(): void
    {
        $this->copyProjectSettings();
        file_put_contents($this->root . '/config/appsettings.testing.yaml', 'logging: {output: file}');
        $loader = new ConfigurationLoader($this->root, [
            'APP_ENV' => 'testing',
            'DB_NAME' => 'library_test',
            'DB_USERNAME' => 'test_user',
            'DB_PASSWORD' => 'synthetic',
        ]);

        $logging = $loader->load()->logging;

        self::assertSame('file', $logging->output);
        self::assertSame($this->root . '/var/log/library.log', $logging->filePath);
        self::assertSame(7, $logging->maxFiles);
        self::assertDirectoryDoesNotExist($this->root . '/var');
    }

    /** Exercise getenv() in a child process so putenv() cannot affect other tests. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testProcessVariablesOverrideDotenv(): void
    {
        $this->copyProjectSettings();
        file_put_contents($this->root . '/.env', "APP_ENV=development\nDB_PORT=3307\nDB_NAME=local_library");
        putenv('APP_ENV=testing');
        putenv('DB_PORT=3310');
        putenv('DB_HOST=test-db');
        putenv('DB_NAME=library_test');
        putenv('DB_USERNAME=test_user');
        putenv('DB_PASSWORD=synthetic');

        $configuration = (new ConfigurationLoader($this->root))->load();

        self::assertSame(Environment::Testing, $configuration->environment);
        self::assertSame(3310, $configuration->database->port);
        self::assertSame('library_test', $configuration->database->name);
        self::assertSame('test_user', $configuration->database->username);
    }

    /** External database settings apply only to development and cannot replace unrelated options. */
    public function testIdeDatabaseOverrides(): void
    {
        $this->copyProjectSettings();
        file_put_contents($this->root . '/.env', "DB_NAME=original\nDB_USERNAME=test_user\nDB_PASSWORD=synthetic");
        file_put_contents($this->root . '/.env.ide', <<<'ENV'
            DB_HOST=127.0.0.1
            DB_PORT=3307
            DB_NAME=library_dev
            DB_USERNAME=dev_user
            DB_PASSWORD=synthetic_dev
            APP_ENV=production
            INITIAL_ADMIN_USERNAME=ignored
            ENV);
        $env = ['APP_ENV' => 'development'];
        $loader = new ConfigurationLoader($this->root, $env);
        $db = $loader->load()->database;
        self::assertSame('127.0.0.1', $db->host);
        self::assertSame(3307, $db->port);
        self::assertSame('library_dev', $db->name);
        self::assertSame('dev_user', $db->username);
        self::assertSame('synthetic_dev', $db->password());
        self::assertSame('admin', $loader->loadAdmin()->username);
        $override = new ConfigurationLoader($this->root, $env + ['DB_PORT' => '3310']);
        self::assertSame(3310, $override->load()->database->port);
        foreach (['testing', 'production'] as $environment) {
            $config = (new ConfigurationLoader($this->root, ['APP_ENV' => $environment]))->load();
            self::assertSame('original', $config->database->name);
        }
    }

    /** A partial external configuration must not inherit credentials from the managed database. */
    public function testIncompleteIdeDatabaseIsRejected(): void
    {
        $this->copyProjectSettings();
        file_put_contents($this->root . '/.env.ide', "DB_HOST=127.0.0.1\nDB_PORT=3306\nDB_NAME=library_dev");
        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('DB_USERNAME is required in .env.ide.');
        (new ConfigurationLoader($this->root, ['APP_ENV' => 'development']))->load();
    }

    /** The default production configuration must bind the option groups. */
    public function testLoadBindsProductionSettings(): void
    {
        $this->copyProjectSettings();
        $loader = new ConfigurationLoader($this->root, [
            'DB_NAME' => 'library_test',
            'DB_USERNAME' => 'test_user',
            'DB_PASSWORD' => 'synthetic',
        ]);

        $configuration = $loader->load();

        self::assertSame(Environment::Production, $configuration->environment);
        self::assertFalse($configuration->app->debug);
        self::assertSame('Library', $configuration->app->name);
        self::assertSame('mariadb', $configuration->database->host);
        self::assertSame(3306, $configuration->database->port);
        self::assertSame('library_test', $configuration->database->name);
        self::assertSame(5242880, $configuration->import->maxFileSizeBytes);
        self::assertSame(1000, $configuration->import->maxItems);
        self::assertSame(32, $configuration->tokens->tokenLengthBytes);
        self::assertSame(900, $configuration->tokens->accessTokenTtlSeconds);
        self::assertSame(28800, $configuration->tokens->sessionTtlSeconds);
    }

    /** Runtime values override individual dotenv entries while other entries override YAML. */
    public function testLoadCombinesAllSourcesWithoutExposingCredentialsInRawSettings(): void
    {
        $this->copyProjectSettings();
        file_put_contents($this->root . '/config/appsettings.development.yaml', <<<'YAML'
            app: {debug: true}
            database: {port: 3307}
            import: {maxItems: 25}
            YAML);
        file_put_contents($this->root . '/.env', <<<'ENV'
            APP_ENV=development
            DB_HOST=local-db
            DB_PORT=3308
            DB_NAME=local_library
            DB_USERNAME=local_user
            DB_PASSWORD=local_value
            ENV);
        $loader = new ConfigurationLoader($this->root, [
            'DB_HOST' => 'runtime-db',
            'DB_PORT' => '3309',
            'DB_PASSWORD' => ' runtime value ',
        ]);

        $configuration = $loader->load();

        self::assertSame(Environment::Development, $configuration->environment);
        self::assertTrue($configuration->app->debug);
        self::assertSame(25, $configuration->import->maxItems);
        self::assertSame(5242880, $configuration->import->maxFileSizeBytes);
        self::assertSame('runtime-db', $configuration->database->host);
        self::assertSame(3309, $configuration->database->port);
        self::assertSame('local_library', $configuration->database->name);
        self::assertSame('local_user', $configuration->database->username);
        self::assertSame(' runtime value ', $configuration->database->password());
        self::assertSame(3307, $loader->loadSettings()['database']['port']);
        self::assertArrayNotHasKey('password', $loader->loadSettings()['database']);
    }

    /** A deployment must not silently recover from an empty or malformed override. */
    #[DataProvider('invalidOverrides')]
    public function testInvalidOverridesAreRejected(string $key, string $value, string $expected): void
    {
        $this->copyProjectSettings();
        file_put_contents($this->root . '/.env', <<<'ENV'
            DB_NAME=library_test
            DB_USERNAME=test_user
            DB_PASSWORD=synthetic
            DB_PORT=3307
            ENV);

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage($expected);
        (new ConfigurationLoader($this->root, [$key => $value]))->load();
    }

    /** Include numeric strings PHP would otherwise truncate or interpret as exponents. */
    public static function invalidOverrides(): iterable
    {
        yield 'empty host' => ['DB_HOST', '', 'database.host'];
        yield 'blank name' => ['DB_NAME', ' ', 'database.name'];
        yield 'empty username' => ['DB_USERNAME', '', 'database.username'];
        yield 'empty password' => ['DB_PASSWORD', '', 'database.password'];
        yield 'empty port' => ['DB_PORT', '', 'DB_PORT'];
        yield 'suffix' => ['DB_PORT', '3306abc', 'DB_PORT'];
        yield 'exponent' => ['DB_PORT', '1e3', 'DB_PORT'];
        yield 'port out of range' => ['DB_PORT', '65536', 'database.port'];
    }

    /** Neither YAML nor startup credentials may replace the application's database account. */
    public function testCredentialsMustComeFromDedicatedEnvironmentVariables(): void
    {
        $this->copyProjectSettings();
        file_put_contents($this->root . '/config/appsettings.testing.yaml', 'database: {password: synthetic}');
        $loader = new ConfigurationLoader($this->root, [
            'APP_ENV' => 'testing',
            'DB_NAME' => 'library_test',
            'DB_USERNAME' => 'test_user',
            'DB_ROOT_PASSWORD' => 'synthetic',
            'INITIAL_ADMIN_PASSWORD' => 'synthetic',
        ]);

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('DB_PASSWORD');
        $loader->load();
    }

    /** A stale YAML name must never hide a missing DB_NAME during deployment. */
    public function testDatabaseNameCannotFallBackToYaml(): void
    {
        $this->copyProjectSettings();
        file_put_contents($this->root . '/config/appsettings.testing.yaml', 'database: {name: legacy}');
        $loader = new ConfigurationLoader($this->root, [
            'APP_ENV' => 'testing',
            'DB_USERNAME' => 'test_user',
            'DB_PASSWORD' => 'synthetic',
        ]);

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('DB_NAME is required.');
        $loader->load();
    }

    /** An absent database username must be reported before a connection is attempted. */
    public function testMissingDatabaseUsernameIsRejected(): void
    {
        $this->copyProjectSettings();

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage('DB_USERNAME');
        (new ConfigurationLoader($this->root, ['DB_NAME' => 'library_test']))->load();
    }

    /** Invalid YAML settings must produce a safe configuration error with the field path. */
    #[DataProvider('invalidTypedSettings')]
    public function testInvalidTypedSettingsAreRejected(string $yaml, string $expected): void
    {
        $this->copyProjectSettings();
        file_put_contents($this->root . '/config/appsettings.production.yaml', $yaml);
        $loader = new ConfigurationLoader($this->root, [
            'DB_NAME' => 'library_test',
            'DB_USERNAME' => 'test_user',
            'DB_PASSWORD' => 'synthetic',
        ]);

        $this->expectException(ConfigurationException::class);
        $this->expectExceptionMessage($expected);
        $loader->load();
    }

    /** Distinguish invalid source types from option limits and production-only rules. */
    public static function invalidTypedSettings(): iterable
    {
        yield 'missing import' => ['import: null', 'import.maxFileSizeBytes'];
        yield 'zero file size' => ['import: {maxFileSizeBytes: 0}', 'import.maxFileSizeBytes'];
        yield 'oversized file' => ['import: {maxFileSizeBytes: 5242881}', 'import.maxFileSizeBytes'];
        yield 'string file size' => ['import: {maxFileSizeBytes: "100"}', 'import.maxFileSizeBytes'];
        yield 'negative item limit' => ['import: {maxItems: -1}', 'import.maxItems'];
        yield 'too many items' => ['import: {maxItems: 1001}', 'import.maxItems'];
        yield 'float item limit' => ['import: {maxItems: 1.5}', 'import.maxItems'];
        yield 'production cookie' => ['auth: {cookies: {secure: false}}', 'auth.cookies.secure'];
        yield 'readable cookie' => ['auth: {cookies: {httpOnly: false}}', 'auth.cookies'];
        yield 'insecure origin' => ['auth: {csrf: {trustedOrigins: ["http://library.test"]}}', 'auth.csrf.trustedOrigins'];
        yield 'wildcard csrf' => ['auth: {csrf: {trustedOrigins: ["*"]}}', 'auth.csrf.trustedOrigins'];
        yield 'empty login budget' => ['auth: {rateLimit: {maxAttempts: 0}}', 'auth.rateLimit'];
        yield 'production debug' => ['app: {debug: true}', 'app.debug must be false'];
        foreach (['enabled', 'includeDuration', 'includeRequestId'] as $key) {
            yield "invalid request option $key" => [
                'logging: {request: {' . $key . ': "false"}}',
                'logging.request.' . $key,
            ];
        }
        yield 'wildcard origin' => ['cors: {allowedOrigins: ["*"]}', 'cors.allowedOrigins'];
        yield 'origin path' => ['cors: {allowedOrigins: ["https://example.test/a"]}', 'cors.allowedOrigins'];
        yield 'missing origins' => ['cors: {enabled: true, allowedOrigins: []}', 'cors.allowedOrigins'];
        yield 'method list' => ['cors: {allowedMethods: GET}', 'cors.allowedMethods'];
        yield 'wildcard header' => ['cors: {allowedHeaders: ["*"]}', 'cors.allowedHeaders'];
        yield 'invalid exposed header' => ['cors: {exposedHeaders: ["X ID"]}', 'cors.exposedHeaders'];
        yield 'invalid age' => ['cors: {maxAge: -1}', 'cors.maxAge'];
        yield 'invalid log channel' => ['logging: {channel: " "}', 'logging.channel'];
        yield 'invalid log level' => ['logging: {level: verbose}', 'logging.level'];
        yield 'invalid log format' => ['logging: {format: xml}', 'logging.format'];
        yield 'unsupported log destination' => ['logging: {output: stdout}', 'logging.output'];
        yield 'missing log file settings' => ['logging: {output: file, file: null}', 'logging.file.path'];
        yield 'public file' => ['logging: {output: file, file: {path: public/out.log}}', 'logging.file.path'];
        yield 'path traversal' => ['logging: {output: file, file: {path: var/log/../out.log}}', 'logging.file.path'];
        yield 'unlimited retention' => ['logging: {output: file, file: {maxFiles: 0}}', 'logging.file.maxFiles'];
        yield 'quoted retention' => ['logging: {output: file, file: {maxFiles: "7"}}', 'logging.file.maxFiles'];
        yield 'quoted Swagger flag' => ['swagger: {enabled: "false"}', 'swagger.enabled must have type bool'];
        yield 'missing Swagger flag' => ['swagger: null', 'swagger.enabled is required'];
        yield 'quoted boolean' => ['app: {debug: "false"}', 'app.debug must have type bool'];
        yield 'numeric version' => ['app: {version: 1}', 'app.version'];
        yield 'null host' => ['database: {host: null}', 'database.host'];
        yield 'quoted port' => ['database: {port: "3306"}', 'database.port'];
        yield 'missing tokens' => ['auth: null', 'auth.tokens.tokenLengthBytes'];
        yield 'float TTL' => ['auth: {tokens: {sessionTtlSeconds: 1.5}}', 'auth.tokens.sessionTtlSeconds'];
        yield 'invalid TTL' => ['auth: {tokens: {accessTokenTtlSeconds: 901}}', 'auth.tokens.accessTokenTtlSeconds'];
    }

    /** Runtime secrets override dotenv without exposing the password in debug output. */
    public function testAdminSettings(): void
    {
        copy(dirname(__DIR__, 3) . '/config/appsettings.yaml', $this->root . '/config/appsettings.yaml');
        file_put_contents($this->root . '/.env', 'INITIAL_ADMIN_PASSWORD=local');
        $loader = new ConfigurationLoader($this->root, [
            'INITIAL_ADMIN_USERNAME' => 'operator',
            'INITIAL_ADMIN_PASSWORD' => ' synthetic ',
        ]);
        $admin = $loader->loadAdmin();
        self::assertSame('operator', $admin->username);
        self::assertSame(' synthetic ', $admin->password());
        self::assertStringNotContainsString('synthetic', print_r($admin, true));

        file_put_contents($this->root . '/config/appsettings.production.yaml', 'initialization: {admin: {enabled: false}}');
        self::assertNull($loader->loadAdmin());
    }

    /** Reject usernames that cannot fit the database column without truncation. */
    public function testAdminUsernameLength(): void
    {
        copy(dirname(__DIR__, 3) . '/config/appsettings.yaml', $this->root . '/config/appsettings.yaml');
        $loader = new ConfigurationLoader($this->root, ['INITIAL_ADMIN_USERNAME' => str_repeat('ř', 101)]);
        $this->expectException(ConfigurationException::class);
        $loader->loadAdmin();
    }

    /** The IDE client needs both CORS and CSRF access while Swagger stays on the API origin. */
    public function testDevelopmentClientOrigins(): void
    {
        $this->copyProjectSettings();
        $config = (new ConfigurationLoader($this->root, [
            'APP_ENV' => 'development',
            'DB_NAME' => 'library_test',
            'DB_USERNAME' => 'test_user',
            'DB_PASSWORD' => 'synthetic',
        ]))->load();
        $client = 'http://localhost:10000';
        self::assertSame([$client], $config->cors->allowedOrigins);
        self::assertEqualsCanonicalizing([$client, 'http://localhost:8080'], $config->login->trustedOrigins);
    }

    /** Production needs a configured trusted origin even when cross-origin access is disabled. */
    public function testProductionLoginOriginOverride(): void
    {
        $this->copyProjectSettings();
        $env = ['DB_NAME' => 'library_test', 'DB_USERNAME' => 'test_user', 'DB_PASSWORD' => 'synthetic'];
        self::assertSame([], (new ConfigurationLoader($this->root, $env))->load()->login->trustedOrigins);
        $env['AUTH_TRUSTED_ORIGIN'] = 'https://library.test';
        $config = (new ConfigurationLoader($this->root, $env))->load();
        self::assertSame(['https://library.test'], $config->login->trustedOrigins);
        self::assertFalse($config->cors->enabled);
        self::assertTrue($config->login->secure);
    }
}
