<?php
declare(strict_types=1);

namespace Library\Users;

use Library\Configuration\ConfigurationException;
use Library\Configuration\Options\AdminOptions;
use Library\Database\Transaction;
use Ramsey\Uuid\Uuid;
use SensitiveParameter;

final readonly class AdminInitializer
{
    public function __construct(private Transaction $transaction, private AdminRepository $admins)
    {
    }

    public function initialize(#[SensitiveParameter] AdminOptions $admin): void
    {
        $this->admins->lock();
        try {
            if ($this->admins->exists($admin->username)) {
                return;
            }

            $password = $admin->password();
            if ($password === null || trim($password) === '') {
                throw new ConfigurationException('INITIAL_ADMIN_PASSWORD is required to create the administrator.');
            }
            $hash = password_hash($password, PASSWORD_ARGON2ID);
            $id = Uuid::uuid7()->toString();
            $this->transaction->run(function () use ($id, $admin, $hash): void {
                $this->admins->insertUser($id, $admin->username, $admin->givenNames, $admin->familyName);
                $this->admins->insertCredentials($id, $hash);
            });
        } finally {
            $this->admins->unlock();
        }
    }
}
