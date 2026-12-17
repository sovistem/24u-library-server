<?php
declare(strict_types=1);

namespace Library\Auth;

use Library\Http\ValidationException;
use SensitiveParameter;
use SensitiveParameterValue;

final readonly class LoginInput
{
    private function __construct(public string $username, public SensitiveParameterValue $password)
    {
    }

    public static function fromJson(#[SensitiveParameter] string $body): self
    {
        $data = json_decode($body, flags: JSON_THROW_ON_ERROR);
        $errors = [];
        foreach (['username', 'password'] as $field) {
            if (!isset($data->$field) || !is_string($data->$field) || trim($data->$field) === '') {
                $errors[$field] = ['REQUIRED'];
            }
        }
        if (!isset($errors['username']) && !preg_match('/^.{1,100}$/uD', $data->username)) {
            $errors['username'] = ['INVALID_USERNAME'];
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return new self($data->username, new SensitiveParameterValue($data->password));
    }
}
