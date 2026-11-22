<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\HttpException;
use App\Core\Logger;
use App\Core\Session;
use App\Repositories\LoginThrottle;
use App\Repositories\UserRepository;

final class AuthService
{
    private static bool $resolved = false;
    private static ?array $cached = null;

    public function __construct(
        private readonly UserRepository $users = new UserRepository(),
        private readonly LoginThrottle $throttle = new LoginThrottle(),
    ) {
    }

    /** @return array{id:int,username:string,email:string,role:string} */
    public function attempt(string $login, string $password, string $ip): array
    {
        $login = trim($login);

        if ($this->throttle->isLocked($ip, $login)) {
            Logger::warning('Login bloccato: troppi tentativi', ['ip' => $ip, 'login' => $login], 'auth', 'SECURITY_ERROR');
            throw new HttpException(
                429,
                'Troppi tentativi di accesso. Riprova piu\' tardi.',
                'TOO_MANY_ATTEMPTS',
                'SECURITY_ERROR',
                ['Retry-After' => (string) $this->throttle->windowSeconds()]
            );
        }

        $user = $this->users->findByLogin($login);
        // La verifica avviene sempre, anche per utenti inesistenti, per non rivelare quali esistono.
        $hash = $user['password_hash'] ?? password_hash(bin2hex(random_bytes(8)), PASSWORD_DEFAULT);
        $passwordOk = password_verify($password, $hash);

        if (!$passwordOk || $user === null || (int) $user['is_active'] !== 1) {
            $this->throttle->recordFailure($ip, $login);
            Logger::warning('Login fallito', ['ip' => $ip, 'login' => $login], 'auth', 'SECURITY_ERROR');
            throw new HttpException(401, 'Credenziali non valide.', 'INVALID_CREDENTIALS', 'SECURITY_ERROR');
        }

        $this->throttle->clear($ip, $login);
        if (password_needs_rehash($user['password_hash'], PASSWORD_DEFAULT)) {
            $this->users->updatePasswordHash((int) $user['id'], password_hash($password, PASSWORD_DEFAULT));
        }
        $this->users->touchLastLogin((int) $user['id']);

        Session::start();
        Session::regenerate();
        Session::set('user_id', (int) $user['id']);
        self::$resolved = false;

        Logger::info('Login effettuato', ['ip' => $ip, 'user_id' => (int) $user['id']], 'auth', 'SECURITY_ERROR');
        return self::present($user);
    }

    /** Cambio password dell'utente corrente. */
    public function changePassword(int $userId, string $current, string $new): void
    {
        $user = $this->users->findById($userId) ?? throw new HttpException(404, 'Utente non trovato.', 'NOT_FOUND');
        $min = (int) \App\Core\Config::get('security.password_min_length', 12);
        if (!password_verify($current, (string) $user['password_hash'])) {
            Logger::warning('Cambio password: password attuale errata', ['user_id' => $userId], 'auth', 'SECURITY_ERROR');
            throw new HttpException(422, 'Dati non validi.', 'VALIDATION_FAILED', 'VALIDATION_ERROR', [], ['current_password' => 'La password attuale non e\' corretta.']);
        }
        if (mb_strlen($new) < $min || strlen($new) > 1024) {
            throw new HttpException(422, 'Dati non validi.', 'VALIDATION_FAILED', 'VALIDATION_ERROR', [], ['new_password' => "Almeno {$min} caratteri."]);
        }
        $this->users->updatePasswordHash($userId, password_hash($new, PASSWORD_DEFAULT));
        Session::regenerate();
        Logger::info('Password modificata', ['user_id' => $userId], 'auth', 'SECURITY_ERROR');
    }

    public function logout(): void
    {
        $user = $this->currentUser();
        Session::start();
        Session::invalidate();
        self::$resolved = false;
        if ($user !== null) {
            Logger::info('Logout', ['user_id' => $user['id']], 'auth', 'SECURITY_ERROR');
        }
    }

    /** @return array{id:int,username:string,email:string,role:string}|null */
    public function currentUser(): ?array
    {
        if (self::$resolved) {
            return self::$cached;
        }
        self::$resolved = true;
        self::$cached = null;

        // Non crea una sessione per chi non ha un cookie di sessione.
        $name = (string) \App\Core\Config::get('security.session.name');
        if (session_status() !== PHP_SESSION_ACTIVE && !isset($_COOKIE[$name])) {
            return null;
        }
        $id = Session::get('user_id');
        if (!is_int($id)) {
            return null;
        }
        $user = $this->users->findById($id);
        if ($user === null || (int) $user['is_active'] !== 1) {
            Session::invalidate();
            return null;
        }
        return self::$cached = self::present($user);
    }

    /** @param array<string,mixed> $u */
    public static function present(array $u): array
    {
        return ['id' => (int) $u['id'], 'username' => (string) $u['username'], 'email' => (string) $u['email'], 'role' => (string) $u['role']];
    }
}
