<?php
declare(strict_types=1);

namespace Library\Users;

use Library\Configuration\ConfigurationException;
use Library\Configuration\Options\AdminOptions;
use PDO;
use Ramsey\Uuid\Uuid;
use SensitiveParameter;
use Throwable;

final readonly class AdminInitializer
{
    public function __construct(private PDO $db, private AdminRepository $admins)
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
            $this->db->beginTransaction();
            try {
                $this->admins->insertUser($id, $admin->username, $admin->givenNames, $admin->familyName);
                $this->admins->insertCredentials($id, $hash);
                $this->db->commit();
            } catch (Throwable $error) {
                $this->db->rollBack();
                throw $error;
            }
        } finally {
            $this->admins->unlock();
        }
    }
}
