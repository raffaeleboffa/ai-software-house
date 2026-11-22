<?php
declare(strict_types=1);

namespace App\Repositories;

use App\Core\Database;

final class UserRepository
{
    private const COLUMNS = 'id, username, email, password_hash, role, is_active, last_login_at, created_at';

    /** @return array<string,mixed>|null */
    public function findById(int $id): ?array
    {
        return Database::fetchOne('SELECT ' . self::COLUMNS . ' FROM users WHERE id = ?', [$id]);
    }

    /** @return array<string,mixed>|null */
    public function findByLogin(string $login): ?array
    {
        return Database::fetchOne(
            'SELECT ' . self::COLUMNS . ' FROM users WHERE username = :l1 OR email = :l2 LIMIT 1',
            ['l1' => $login, 'l2' => $login]
        );
    }

    public function create(string $username, string $email, string $passwordHash, string $role): int
    {
        return Database::insert(
            'INSERT INTO users (username, email, password_hash, role) VALUES (?, ?, ?, ?)',
            [$username, $email, $passwordHash, $role]
        );
    }

    public function updatePasswordHash(int $id, string $hash): void
    {
        Database::execute('UPDATE users SET password_hash = ? WHERE id = ?', [$hash, $id]);
    }

    public function touchLastLogin(int $id): void
    {
        Database::execute('UPDATE users SET last_login_at = UTC_TIMESTAMP() WHERE id = ?', [$id]);
    }

    public function count(): int
    {
        return (int) Database::fetchValue('SELECT COUNT(*) FROM users');
    }
}
