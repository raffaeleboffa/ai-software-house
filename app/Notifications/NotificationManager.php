<?php
declare(strict_types=1);

namespace App\Notifications;

use App\Core\Database;

/**
 * Avvisi per approvazioni e problemi. Ogni avviso nasce da un evento di sistema; l'utente lo riceve
 *  1) nel browser (suono, notifica del desktop, riquadro) se una pagina dell'app e' aperta con l'audio attivo;
 *  2) sul PC (beep di Windows) quando il browser non e' in grado di suonare, anche a pagina chiusa;
 *  3) ripetuto a intervalli finche' non viene letto o risolto.
 */
final class NotificationManager
{
    /** Evento -> [tipo avviso, gravita', titolo]. */
    private const MAP = [
        'PLAN_READY' => ['APPROVAL_PLAN', 'attention', 'Piano da approvare'],
        'TASK_AWAITING_APPROVAL' => ['APPROVAL_TASK', 'attention', 'Risultato da approvare'],
        'TASK_FAILED' => ['TASK_FAILED', 'problem', 'Task fallito'],
        'TASK_BLOCKED' => ['TASK_BLOCKED', 'problem', 'Task bloccato'],
        'PROPOSAL_READY' => ['APPROVAL_PROPOSAL', 'attention', 'Proposta del PM da approvare'],
        'PROJECT_COMPLETED' => ['PROJECT_COMPLETED', 'info', 'Progetto completato'],
        'WORKER_RESTART_LIMIT' => ['WORKER_LIMIT', 'problem', 'Worker instabili'],
        'WORKER_RESTART_FAILED' => ['WORKER_FAILED', 'problem', 'Worker non riavviato'],
    ];

    /** @return array{0:string,1:string,2:string}|null pura, testabile */
    public static function mapEvent(string $eventType): ?array
    {
        return self::MAP[$eventType] ?? null;
    }

    /** @return array{sound:bool,desktop:bool,pc_sound:bool,volume:float,repeat_minutes:int} */
    public static function defaults(): array
    {
        return ['sound' => true, 'desktop' => true, 'pc_sound' => true, 'volume' => 0.6, 'repeat_minutes' => 3];
    }

    /** @param array<string,mixed> $ctx project_id, task_id */
    public function fromEvent(string $eventType, string $message, array $ctx = []): void
    {
        $m = self::mapEvent($eventType);
        if ($m === null) {
            return;
        }
        [$type, $severity, $title] = $m;
        $projectId = isset($ctx['project_id']) ? (int) $ctx['project_id'] : null;
        if ($projectId !== null) {
            $name = Database::fetchValue('SELECT name FROM projects WHERE id = ?', [$projectId]);
            if (is_string($name) && $name !== '') {
                $title .= ' — ' . mb_substr($name, 0, 80);
            }
        }
        Database::insert(
            'INSERT INTO notifications (type, severity, title, message, project_id, task_id) VALUES (?, ?, ?, ?, ?, ?)',
            [$type, $severity, mb_substr($title, 0, 190), mb_substr($message, 0, 500), $projectId, isset($ctx['task_id']) ? (int) $ctx['task_id'] : null]
        );
        if ($severity !== 'info') {
            $this->playOnPc($severity);
        }
    }

    /** @return array{sound:bool,desktop:bool,pc_sound:bool,volume:float,repeat_minutes:int} */
    public function settings(): array
    {
        $json = Database::fetchValue("SELECT setting_value FROM system_settings WHERE setting_key = 'notifications'");
        $saved = is_string($json) ? json_decode($json, true) : null;
        $d = self::defaults();
        if (is_array($saved)) {
            foreach ($d as $k => $v) {
                if (array_key_exists($k, $saved) && gettype($saved[$k]) === gettype($v)) {
                    $d[$k] = $saved[$k];
                }
            }
        }
        return $d;
    }

    /** @param array<string,mixed> $in @return array<string,mixed> errori per campo (vuoto = salvato) */
    public function saveSettings(array $in, ?int $userId): array
    {
        $cur = $this->settings();
        $errors = [];
        foreach (['sound', 'desktop', 'pc_sound'] as $k) {
            if (array_key_exists($k, $in)) {
                $cur[$k] = (bool) $in[$k];
            }
        }
        if (array_key_exists('volume', $in)) {
            if (is_numeric($in['volume']) && (float) $in['volume'] >= 0.1 && (float) $in['volume'] <= 1.0) {
                $cur['volume'] = round((float) $in['volume'], 2);
            } else {
                $errors['volume'] = 'Da 0.1 a 1.';
            }
        }
        if (array_key_exists('repeat_minutes', $in)) {
            if (is_numeric($in['repeat_minutes']) && (int) $in['repeat_minutes'] >= 0 && (int) $in['repeat_minutes'] <= 60) {
                $cur['repeat_minutes'] = (int) $in['repeat_minutes'];
            } else {
                $errors['repeat_minutes'] = 'Da 0 (mai) a 60 minuti.';
            }
        }
        if ($errors === []) {
            Database::execute(
                "INSERT INTO system_settings (setting_key, setting_value, updated_by) VALUES ('notifications', ?, ?)
                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by = VALUES(updated_by)",
                [json_encode($cur), $userId]
            );
        }
        return $errors;
    }

    /** @return list<array<string,mixed>> avvisi con id > $afterId, dal piu' vecchio */
    public function since(int $afterId, int $limit = 50): array
    {
        $limit = max(1, min(200, $limit));
        return Database::fetchAll("SELECT id, type, severity, title, message, project_id, task_id, created_at FROM notifications WHERE id > ? ORDER BY id ASC LIMIT {$limit}", [$afterId]);
    }

    /** @return list<array<string,mixed>> non letti, dal piu' recente */
    public function unread(int $limit = 10): array
    {
        $limit = max(1, min(50, $limit));
        return Database::fetchAll("SELECT id, type, severity, title, message, project_id, task_id, created_at FROM notifications WHERE read_at IS NULL ORDER BY id DESC LIMIT {$limit}");
    }

    public function urgentUnreadCount(): int
    {
        return (int) Database::fetchValue("SELECT COUNT(*) FROM notifications WHERE read_at IS NULL AND severity IN ('attention','problem')");
    }

    public function lastId(): int
    {
        return (int) Database::fetchValue('SELECT COALESCE(MAX(id), 0) FROM notifications');
    }

    /**
     * Segna come letti. Filtri combinabili: ids, project_id, task_id, types; all = tutti.
     *
     * @param array{ids?:list<int>,project_id?:?int,task_id?:?int,types?:list<string>,all?:bool} $f
     */
    public function markRead(array $f): int
    {
        $where = ['read_at IS NULL'];
        $p = [];
        if (empty($f['all'])) {
            $scoped = false;
            if (!empty($f['ids'])) {
                $ids = array_map('intval', $f['ids']);
                $where[] = 'id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
                array_push($p, ...$ids);
                $scoped = true;
            }
            if (!empty($f['project_id'])) {
                $where[] = 'project_id = ?';
                $p[] = (int) $f['project_id'];
                $scoped = true;
            }
            if (!empty($f['task_id'])) {
                $where[] = 'task_id = ?';
                $p[] = (int) $f['task_id'];
                $scoped = true;
            }
            if (!$scoped) {
                return 0;
            }
            if (!empty($f['types'])) {
                $where[] = 'type IN (' . implode(',', array_fill(0, count($f['types']), '?')) . ')';
                array_push($p, ...array_values($f['types']));
            }
        }
        return Database::execute('UPDATE notifications SET read_at = NOW(3) WHERE ' . implode(' AND ', $where), $p);
    }

    // ---------------------------------------------------------------- suono sul PC

    private static function stamp(string $name): string
    {
        $dir = BASE_PATH . '/storage/cache';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        return $dir . '/' . $name . '.stamp';
    }

    private static function age(string $name): int
    {
        $f = self::stamp($name);
        return is_file($f) ? time() - (int) filemtime($f) : PHP_INT_MAX;
    }

    /** Il browser comunica che sta riproducendo l'audio: il PC non deve suonare in parallelo. */
    public function touchBrowserAudio(): void
    {
        @touch(self::stamp('browser_audio'));
    }

    /**
     * Beep di Windows tramite PowerShell. Salta se il browser sta gia' suonando, se e' stato appena
     * suonato (anti-raffica) o se le impostazioni lo vietano. Con $force ignora tutto (pulsante di prova).
     */
    public function playOnPc(string $severity, bool $force = false): bool
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            return false;
        }
        if (!$force) {
            if (!$this->settings()['pc_sound'] || self::age('browser_audio') < 25 || self::age('pc_sound') < 15) {
                return false;
            }
        }
        @touch(self::stamp('pc_sound'));
        @touch(self::stamp('pc_remind'));
        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
        if (!function_exists('popen') || in_array('popen', $disabled, true)) {
            return false;
        }
        $beeps = $severity === 'problem' ? [[440, 220], [440, 220], [330, 500]] : [[880, 180], [1175, 320]];
        $ps = implode(';', array_map(static fn(array $b): string => '[console]::beep(' . (int) $b[0] . ',' . (int) $b[1] . ')', $beeps));
        $h = @popen('start "" /B powershell -NoProfile -NonInteractive -WindowStyle Hidden -Command "' . $ps . '"', 'r');
        if ($h === false) {
            return false;
        }
        pclose($h);
        return true;
    }

    /** Promemoria sonoro sul PC finche' ci sono avvisi urgenti non letti. Chiamato dai worker. */
    public function remind(): void
    {
        $minutes = (int) $this->settings()['repeat_minutes'];
        if ($minutes <= 0 || self::age('pc_remind') < $minutes * 60 || !$this->settings()['pc_sound']) {
            return;
        }
        @touch(self::stamp('pc_remind')); // evita di rifare il controllo a ogni ciclo
        if ($this->urgentUnreadCount() > 0) {
            $this->playOnPc('attention');
        }
    }
}
