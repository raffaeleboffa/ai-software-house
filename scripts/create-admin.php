<?php
declare(strict_types=1);

// Uso: php scripts/create-admin.php --username=admin --email=admin@example.com
// La password viene chiesta in modo interattivo, oppure letta da AISH_ADMIN_PASSWORD.
if (PHP_SAPI !== 'cli') {
    exit("Solo CLI.\n");
}
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Config;
use App\Core\Logger;
use App\Repositories\UserRepository;

$opts = getopt('', ['username:', 'email:', 'role::']);
$username = (string) ($opts['username'] ?? '');
$email = (string) ($opts['email'] ?? '');
$role = (string) ($opts['role'] ?? 'admin');

if (!preg_match('/^[A-Za-z0-9_.-]{3,64}$/', $username)) {
    fwrite(STDERR, "Username non valido (3-64 caratteri: lettere, numeri, _ . -).\n");
    exit(2);
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 190) {
    fwrite(STDERR, "Email non valida.\n");
    exit(2);
}
if (!in_array($role, ['admin', 'operator', 'viewer'], true)) {
    fwrite(STDERR, "Ruolo non valido.\n");
    exit(2);
}

$password = getenv('AISH_ADMIN_PASSWORD') ?: '';
if ($password === '') {
    $tty = function_exists('posix_isatty') && posix_isatty(STDIN);
    echo 'Password: ';
    if ($tty) {
        shell_exec('stty -echo');
    }
    $password = rtrim((string) fgets(STDIN), "\r\n");
    if ($tty) {
        shell_exec('stty echo');
        echo "\n";
    }
}
$min = (int) Config::get('security.password_min_length', 12);
if (mb_strlen($password) < $min) {
    fwrite(STDERR, "La password deve avere almeno {$min} caratteri.\n");
    exit(2);
}

try {
    $id = (new UserRepository())->create($username, $email, password_hash($password, PASSWORD_DEFAULT), $role);
} catch (PDOException $e) {
    if (($e->errorInfo[1] ?? 0) === 1062) {
        fwrite(STDERR, "Username o email gia' esistenti.\n");
        exit(1);
    }
    throw $e;
}
Logger::info('Utente creato da CLI', ['user_id' => $id, 'role' => $role], 'cli', 'SECURITY_ERROR');
echo "Utente #{$id} ({$role}) creato.\n";
