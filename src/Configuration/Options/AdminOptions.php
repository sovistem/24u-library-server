<?php
declare(strict_types=1);

namespace Library\Configuration\Options;

use Library\Configuration\ConfigurationException;
use SensitiveParameter;

/** Read only by the startup command. Existing accounts need no password. */
final readonly class AdminOptions
{
    public function __construct(
        public string $username,
        public string $givenNames,
        public string $familyName,
        #[SensitiveParameter] private ?string $password
    ) {
        foreach (['username' => 100, 'givenNames' => 255, 'familyName' => 255] as $field => $limit) {
            $value = $this->$field;
            if (trim($value) === '' || !preg_match('/^.{1,' . $limit . '}$/uD', $value)) {
                throw new ConfigurationException("Invalid initialization.admin.$field.");
            }
        }
    }

    public function password(): ?string
    {
        return $this->password;
    }

    public function __debugInfo(): array
    {
        return ['username' => $this->username];
    }
}
