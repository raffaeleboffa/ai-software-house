<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\Database;
use App\Core\Env;
use App\Core\HttpException;
use App\Core\Logger;
use App\Core\Migrator;
use App\Repositories\UserRepository;
use PDO;
use PDOException;

/** Installazione guidata dal browser: crea il database, .env, tabelle e primo amministratore. */
final class SetupService
{
    public function isInstalled(): bool
    {
        return $this->state()['state'] === 'installed';
    }

    /**
     * installed = database raggiungibile con almeno un utente; not_installed = serve l'installazione;
     * unreachable = database spento o credenziali in .env errate (NON e' un'installazione da rifare).
     *
     * @return array{state:string,error:?string}
     */
    public function state(): array
    {
        try {
            $n = (int) Database::fetchValue('SELECT COUNT(*) FROM users');
            return ['state' => $n > 0 ? 'installed' : 'not_installed', 'error' => null];
        } catch (PDOException $e) {
            $c = $e->errorInfo[1] ?? $e->getCode();
            return ['state' => self::classify(is_numeric($c) ? (int) $c : 0, is_file(BASE_PATH . '/.env')), 'error' => $e->getMessage()];
        } catch (\Throwable $e) {
            return ['state' => 'unreachable', 'error' => $e->getMessage()];
        }
    }

    /** Codice d'errore del driver MySQL -> stato. Pura, testabile. */
    public static function classify(int $driverCode, bool $envExists): string
    {
        return match (true) {
            $driverCode === 1146, $driverCode === 1049 => 'not_installed',
            $driverCode === 1045 => $envExists ? 'unreachable' : 'not_installed',
            default => 'unreachable',
        };
    }

    /**
     * Collega l'app a un database GIA' installato (es. dopo aver sostituito la cartella e perso .env):
     * non crea utenti, scrive solo .env e, se indicata, la APP_KEY precedente.
     *
     * @param array<string,mixed> $d
     * @return array{users:int}
     */
    public function connectExisting(array $d): array
    {
        if ($this->isInstalled()) {
            throw new HttpException(403, 'L\'applicazione e\' gia\' collegata a un database installato.', 'ALREADY_INSTALLED', 'SECURITY_ERROR');
        }
        $in = $this->validate($d, false);
        $key = null;
        $rawKey = is_string($d['app_key'] ?? null) ? trim($d['app_key']) : '';
        if ($rawKey !== '') {
            $key = str_starts_with($rawKey, 'base64:') ? $rawKey : 'base64:' . $rawKey;
            $bin = base64_decode(substr($key, 7), true);
            if ($bin === false || strlen($bin) !== 32) {
                throw new HttpException(422, 'Dati non validi.', 'VALIDATION_FAILED', 'VALIDATION_ERROR', [], ['app_key' => 'Chiave non valida: deve essere la riga APP_KEY del vecchio .env.']);
            }
        }
        try {
            $pdo = new PDO(
                sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4', $in['db_host'], $in['db_port'], $in['db_name']),
                $in['db_user'],
                $in['db_password'],
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]
            );
            $users = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
        } catch (PDOException $e) {
            $c = $e->errorInfo[1] ?? $e->getCode();
            $msg = in_array((int) $c, [1146, 1049], true)
                ? 'In questo database non c\'e\' un\'installazione (tabella utenti assente). Scegli "Nuova installazione".'
                : 'Connessione non riuscita: ' . $e->getMessage();
            throw new HttpException(400, $msg, 'DB_CONNECTION_FAILED', 'DATABASE_ERROR');
        }
        if ($users < 1) {
            throw new HttpException(409, 'Il database non contiene utenti: scegli "Nuova installazione".', 'NO_USERS');
        }

        $values = ['DB_HOST' => $in['db_host'], 'DB_PORT' => (string) $in['db_port'], 'DB_NAME' => $in['db_name'], 'DB_USER' => $in['db_user'], 'DB_PASSWORD' => $in['db_password']];
        if ($key !== null) {
            $values['APP_KEY'] = $key;
        }
        \App\Core\EnvFile::set($values);
        Config::load(BASE_PATH . '/config');
        Database::setConnection(null);
        Logger::info('Database esistente ricollegato', ['users' => $users], 'setup', 'SECURITY_ERROR');
        return ['users' => $users];
    }

    /** @return list<array{id:string,label:string,ok:bool,detail:string}> */
    public function requirements(): array
    {
        $env = BASE_PATH . '/.env';
        $r = [[
            'id' => 'php', 'label' => 'PHP 8.2 o superiore', 'ok' => PHP_VERSION_ID >= 80200,
            'detail' => 'Versione in uso: ' . PHP_VERSION,
        ]];
        foreach (['pdo_mysql' => 'Estensione pdo_mysql', 'mbstring' => 'Estensione mbstring', 'json' => 'Estensione json', 'curl' => 'Estensione curl', 'openssl' => 'Estensione openssl (cifratura API key)'] as $ext => $label) {
            $ok = extension_loaded($ext);
            $r[] = ['id' => $ext, 'label' => $label, 'ok' => $ok, 'detail' => $ok ? 'Attiva' : 'Non attiva: abilitala in php.ini e riavvia Apache'];
        }
        $envOk = is_file($env) ? is_writable($env) : is_writable(BASE_PATH);
        $r[] = ['id' => 'env', 'label' => 'File .env scrivibile', 'ok' => $envOk, 'detail' => $envOk ? 'Ok' : 'Il server web non puo\' scrivere in ' . BASE_PATH];
        $st = BASE_PATH . '/storage';
        $stOk = is_dir($st) && is_writable($st);
        $r[] = ['id' => 'storage', 'label' => 'Cartella storage scrivibile', 'ok' => $stOk, 'detail' => $stOk ? 'Ok' : 'Cartella non scrivibile'];
        return $r;
    }

    /**
     * @param array<string,mixed> $d
     * @return array{migrations:list<string>,admin:array<string,mixed>}
     */
    public function install(array $d): array
    {
        if ($this->isInstalled()) {
            throw new HttpException(403, 'L\'installazione e\' gia\' stata completata.', 'ALREADY_INSTALLED', 'SECURITY_ERROR');
        }
        $in = $this->validate($d);

        foreach ($this->requirements() as $req) {
            if (!$req['ok']) {
                throw new HttpException(422, 'Requisito non soddisfatto: ' . $req['label'], 'REQUIREMENT_FAILED');
            }
        }

        // 1. Connessione al server e creazione del database.
        try {
            $pdo = new PDO(
                sprintf('mysql:host=%s;port=%d;charset=utf8mb4', $in['db_host'], $in['db_port']),
                $in['db_user'],
                $in['db_password'],
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]
            );
            $pdo->exec('CREATE DATABASE IF NOT EXISTS `' . $in['db_name'] . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
        } catch (PDOException $e) {
            throw new HttpException(400, 'Connessione al database non riuscita: ' . $e->getMessage(), 'DB_CONNECTION_FAILED', 'DATABASE_ERROR');
        }

        // 2. Scrittura di .env e ricarica della configurazione.
        \App\Core\EnvFile::set([
            'DB_HOST' => $in['db_host'], 'DB_PORT' => (string) $in['db_port'], 'DB_NAME' => $in['db_name'],
            'DB_USER' => $in['db_user'], 'DB_PASSWORD' => $in['db_password'],
        ]);
        Config::load(BASE_PATH . '/config');
        Database::setConnection(null);

        // 3. Migrazioni e primo amministratore.
        try {
            $done = (new Migrator(BASE_PATH . '/database/migrations'))->migrate();
            $users = new UserRepository();
            $adminId = Database::transaction(function () use ($users, $in): int {
                if ($users->count() > 0) {
                    throw new HttpException(403, 'Esiste gia\' un utente.', 'ALREADY_INSTALLED', 'SECURITY_ERROR');
                }
                return $users->create($in['admin_username'], $in['admin_email'], password_hash($in['admin_password'], PASSWORD_DEFAULT), 'admin');
            });
        } catch (HttpException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $ref = Logger::exception($e, 'setup', 'DATABASE_ERROR', [], 'critical');
            throw new HttpException(500, 'Installazione interrotta: ' . $e->getMessage() . ' Puoi correggere e ripetere l\'operazione.', 'INSTALL_FAILED', 'DATABASE_ERROR', [], ['ref' => $ref]);
        }

        Logger::info('Installazione completata', ['user_id' => $adminId, 'migrations' => $done], 'setup', 'SECURITY_ERROR');
        return ['migrations' => $done, 'admin' => ['id' => $adminId, 'username' => $in['admin_username']]];
    }

    /** @param array<string,mixed> $d @return array<string,mixed> */
    private function validate(array $d, bool $withAdmin = true): array
    {
        $e = [];
        $str = static fn(string $k): string => is_string($d[$k] ?? null) ? $d[$k] : '';

        $host = trim($str('db_host'));
        if (!preg_match('/^[A-Za-z0-9._:-]{1,255}$/', $host)) {
            $e['db_host'] = 'Host non valido.';
        }
        $port = $d['db_port'] ?? 3306;
        $port = is_numeric($port) ? (int) $port : 0;
        if ($port < 1 || $port > 65535) {
            $e['db_port'] = 'Porta non valida.';
        }
        $name = trim($str('db_name'));
        if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $name)) {
            $e['db_name'] = 'Usa solo lettere, numeri e _ (max 64).';
        }
        $user = $str('db_user');
        if ($user === '' || strlen($user) > 64 || preg_match('/[\x00-\x1f]/', $user)) {
            $e['db_user'] = 'Utente non valido.';
        }
        $dbPass = $str('db_password');
        if (strlen($dbPass) > 255 || preg_match('/[\x00-\x1f]/', $dbPass)) {
            $e['db_password'] = 'Password non valida (niente a capo).';
        }
        $au = trim($str('admin_username'));
        $ae = trim($str('admin_email'));
        $ap = $str('admin_password');
        if ($withAdmin) {
            if (!preg_match('/^[A-Za-z0-9_.-]{3,64}$/', $au)) {
                $e['admin_username'] = '3-64 caratteri: lettere, numeri, _ . -';
            }
            if (!filter_var($ae, FILTER_VALIDATE_EMAIL) || strlen($ae) > 190) {
                $e['admin_email'] = 'Email non valida.';
            }
            $min = (int) Config::get('security.password_min_length', 12);
            if (mb_strlen($ap) < $min || strlen($ap) > 1024) {
                $e['admin_password'] = "Almeno {$min} caratteri.";
            }
        }

        if ($e !== []) {
            throw new HttpException(422, 'Dati non validi.', 'VALIDATION_FAILED', 'VALIDATION_ERROR', [], $e);
        }
        return [
            'db_host' => $host, 'db_port' => $port, 'db_name' => $name, 'db_user' => $user, 'db_password' => $dbPass,
            'admin_username' => $au, 'admin_email' => $ae, 'admin_password' => $ap,
        ];
    }
}
