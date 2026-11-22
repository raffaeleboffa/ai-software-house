<?php
declare(strict_types=1);

namespace App\Workspace;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\Logger;

/**
 * Workspace per progetto: file reali su disco (workspace/project-N/source) + versioni nel database.
 *  - ogni scrittura passa dallo staging, viene validata e promossa; un lotto di operazioni e' tutto-o-niente;
 *  - ogni modifica e' una nuova versione attribuita ad agente/utente e task (cronologia, confronto, ripristino);
 *  - nessun codice viene eseguito: la sintassi PHP/JSON si verifica solo con l'analisi, senza eseguire.
 */
final class WorkspaceManager
{
    private const MAX_FILES = 2000;
    private const MAX_PROJECT_BYTES = 52428800;

    public static function root(): string
    {
        return BASE_PATH . '/workspace';
    }

    public static function projectDir(int $projectId): string
    {
        return self::root() . '/project-' . $projectId;
    }

    public static function sourceDir(int $projectId): string
    {
        return self::projectDir($projectId) . '/source';
    }

    private function ensureProject(int $projectId): void
    {
        $root = self::root();
        if (!is_dir($root) && !@mkdir($root, 0775, true) && !is_dir($root)) {
            throw new HttpException(500, 'Impossibile creare la cartella workspace.', 'FILESYSTEM_ERROR', 'FILESYSTEM_ERROR');
        }
        // Difesa in piu' rispetto al .htaccess della radice: il workspace non deve mai essere servito dal web.
        if (!is_file($root . '/.htaccess')) {
            @file_put_contents($root . '/.htaccess', "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder deny,allow\nDeny from all\n</IfModule>\n");
            @file_put_contents($root . '/index.html', '');
        }
        foreach (['', '/source', '/staging', '/artifacts', '/logs'] as $sub) {
            $d = self::projectDir($projectId) . $sub;
            if (!is_dir($d) && !@mkdir($d, 0775, true) && !is_dir($d)) {
                throw new HttpException(500, "Impossibile creare la cartella {$d}.", 'FILESYSTEM_ERROR', 'FILESYSTEM_ERROR');
            }
        }
    }

    // ------------------------------------------------------------------ lettura

    /** @return list<array<string,mixed>> */
    public function tree(int $projectId): array
    {
        return Database::fetchAll(
            "SELECT f.id, f.path, f.size_bytes, v.version_no, f.updated_at, v.author_type,
                    COALESCE(a.name, u.username, v.author_type) AS author, t.number AS task_number
             FROM workspace_files f
             JOIN file_versions v ON v.id = f.current_version_id
             LEFT JOIN agents a ON a.id = v.agent_id LEFT JOIN users u ON u.id = v.user_id LEFT JOIN tasks t ON t.id = v.task_id
             WHERE f.project_id = ? AND f.is_deleted = 0 ORDER BY f.path",
            [$projectId]
        );
    }

    /** @return array<string,mixed>|null file con contenuto attuale e confronto con il disco */
    public function file(int $fileId): ?array
    {
        $f = Database::fetchOne(
            "SELECT f.id, f.project_id, f.path, f.size_bytes, f.sha256, f.is_deleted, f.updated_at, v.id AS version_id, v.version_no, v.content, v.operation, v.author_type, v.message,
                    COALESCE(a.name, u.username, v.author_type) AS author, t.number AS task_number
             FROM workspace_files f JOIN file_versions v ON v.id = f.current_version_id
             LEFT JOIN agents a ON a.id = v.agent_id LEFT JOIN users u ON u.id = v.user_id LEFT JOIN tasks t ON t.id = v.task_id
             WHERE f.id = ?",
            [$fileId]
        );
        if ($f === null) {
            return null;
        }
        $disk = self::sourceDir((int) $f['project_id']) . '/' . $f['path'];
        $f['disk_matches'] = (int) $f['is_deleted'] === 1 ? !is_file($disk) : (is_file($disk) && hash_file('sha256', $disk) === $f['sha256']);
        return $f;
    }

    /** @return array<string,mixed>|null contenuto attuale di un percorso (anche se eliminato: is_deleted) */
    private function current(int $projectId, string $path): ?array
    {
        return Database::fetchOne(
            'SELECT f.id, f.is_deleted, v.content FROM workspace_files f LEFT JOIN file_versions v ON v.id = f.current_version_id WHERE f.project_id = ? AND f.path = ?',
            [$projectId, $path]
        );
    }

    /** Contenuto attuale di un file non eliminato, per percorso. */
    public function readPath(int $projectId, string $path): ?string
    {
        try {
            $path = PathGuard::normalize($path);
        } catch (\InvalidArgumentException) {
            return null;
        }
        $c = $this->current($projectId, $path);
        return ($c !== null && (int) $c['is_deleted'] === 0) ? (string) $c['content'] : null;
    }

    /** @return list<array<string,mixed>> */
    public function history(int $fileId): array
    {
        return Database::fetchAll(
            "SELECT v.id, v.version_no, v.operation, v.size_bytes, v.message, v.created_at, v.author_type, COALESCE(a.name, u.username, v.author_type) AS author, t.number AS task_number
             FROM file_versions v LEFT JOIN agents a ON a.id = v.agent_id LEFT JOIN users u ON u.id = v.user_id LEFT JOIN tasks t ON t.id = v.task_id
             WHERE v.file_id = ? ORDER BY v.version_no DESC",
            [$fileId]
        );
    }

    /** @return array<string,mixed>|null */
    public function version(int $versionId): ?array
    {
        return Database::fetchOne('SELECT id, file_id, version_no, content, operation, created_at FROM file_versions WHERE id = ?', [$versionId]);
    }

    /** @return list<array<string,mixed>> */
    public function operations(int $projectId, int $limit = 60): array
    {
        $limit = max(1, min(200, $limit));
        return Database::fetchAll(
            "SELECT o.id, o.created_at, o.operation, o.path, o.status, o.detail, COALESCE(a.name, u.username, 'sistema') AS author, t.number AS task_number
             FROM file_operations o LEFT JOIN agents a ON a.id = o.agent_id LEFT JOIN users u ON u.id = o.user_id LEFT JOIN tasks t ON t.id = o.task_id
             WHERE o.project_id = ? ORDER BY o.id DESC LIMIT {$limit}",
            [$projectId]
        );
    }

    /** @return list<array{path:string,id:int,matches:list<array{line:int,text:string}>}> */
    public function search(int $projectId, string $query, int $limit = 50): array
    {
        $query = trim($query);
        if (mb_strlen($query) < 2) {
            return [];
        }
        $like = '%' . addcslashes($query, '%_\\') . '%';
        $limit = max(1, min(100, $limit));
        $rows = Database::fetchAll(
            "SELECT f.id, f.path, v.content FROM workspace_files f JOIN file_versions v ON v.id = f.current_version_id
             WHERE f.project_id = ? AND f.is_deleted = 0 AND (v.content LIKE ? OR f.path LIKE ?) ORDER BY f.path LIMIT {$limit}",
            [$projectId, $like, $like]
        );
        $out = [];
        foreach ($rows as $r) {
            $m = [];
            foreach (explode("\n", (string) $r['content']) as $i => $line) {
                if (stripos($line, $query) !== false) {
                    $m[] = ['line' => $i + 1, 'text' => mb_substr(trim($line), 0, 160)];
                    if (count($m) >= 3) {
                        break;
                    }
                }
            }
            $out[] = ['path' => (string) $r['path'], 'id' => (int) $r['id'], 'matches' => $m];
        }
        return $out;
    }

    /** Elenco testuale dei file (per il prompt degli agenti). */
    public function treeText(int $projectId, int $max = 120): string
    {
        $rows = $this->tree($projectId);
        if ($rows === []) {
            return '(il workspace e\' ancora vuoto)';
        }
        $lines = array_map(static fn(array $r): string => $r['path'] . ' (' . $r['size_bytes'] . ' byte, v' . $r['version_no'] . ')', array_slice($rows, 0, $max));
        if (count($rows) > $max) {
            $lines[] = '... e altri ' . (count($rows) - $max) . ' file (usa "@@@ LIST" o "@@@ SEARCH" per trovarli)';
        }
        return implode("\n", $lines);
    }

    /**
     * File attuali toccati da certi task (per fornire al revisore il codice vero e non un riassunto).
     *
     * @param list<int> $taskIds
     * @return list<array{path:string,content:string,version_no:int}>
     */
    public function currentFilesOfTasks(int $projectId, array $taskIds): array
    {
        if ($taskIds === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($taskIds), '?'));
        return Database::fetchAll(
            "SELECT DISTINCT f.path, v2.content, v2.version_no
             FROM file_versions v JOIN workspace_files f ON f.id = v.file_id AND f.project_id = ? AND f.is_deleted = 0
             JOIN file_versions v2 ON v2.id = f.current_version_id
             WHERE v.task_id IN ({$in}) AND v.operation <> 'DELETE' ORDER BY f.path",
            array_merge([$projectId], $taskIds)
        );
    }

    // ------------------------------------------------------------------ scrittura

    /**
     * Applica un lotto di operazioni in modo atomico: se anche una sola e' rifiutata non cambia nulla.
     *
     * @param list<array<string,mixed>> $ops operazioni del FileOpParser
     * @param array{type:string,agent_id?:?int,user_id?:?int,task_id?:?int,permissions?:list<string>,message?:?string} $actor
     * @return array{applied:list<array<string,mixed>>,rejected:list<array{path:string,op:string,reason:string}>}
     */
    public function apply(int $projectId, array $ops, array $actor): array
    {
        $this->ensureProject($projectId);
        $lock = 'aish_ws_' . $projectId;
        if ((int) Database::fetchValue('SELECT GET_LOCK(?, 20)', [$lock]) !== 1) {
            throw new HttpException(409, 'Il workspace e\' occupato da un\'altra operazione: riprova tra poco.', 'WORKSPACE_BUSY');
        }
        try {
            return $this->applyLocked($projectId, $ops, $actor);
        } finally {
            Database::fetchValue('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    /** @param array<string,mixed> $actor */
    private function applyLocked(int $projectId, array $ops, array $actor): array
    {
        $isUser = ($actor['type'] ?? '') === 'user';
        $perms = (array) ($actor['permissions'] ?? []);
        $state = [];
        $rejected = [];
        $reject = static function (string $path, string $op, string $why) use (&$rejected): void {
            $rejected[] = ['path' => $path, 'op' => $op, 'reason' => $why];
        };

        foreach ($ops as $op) {
            $kind = (string) $op['op'];
            $raw = (string) ($op['path'] ?? '');
            try {
                $path = PathGuard::normalize($raw);
            } catch (\InvalidArgumentException $e) {
                $reject($raw, $kind, $e->getMessage());
                continue;
            }
            $k = strtolower($path);
            if (!isset($state[$k])) {
                $cur = $this->current($projectId, $path);
                $exists = $cur !== null && (int) $cur['is_deleted'] === 0;
                $state[$k] = ['path' => $path, 'exists' => $exists, 'file_id' => $cur['id'] ?? null, 'old' => $exists ? (string) $cur['content'] : null, 'content' => $exists ? (string) $cur['content'] : null, 'op' => null];
            }

            if ($kind === 'write') {
                if (!$isUser && !in_array('workspace.write', $perms, true)) {
                    $reject($path, $kind, 'L\'agente non ha il permesso workspace.write.');
                    continue;
                }
                $new = (string) $op['content'];
                $errs = FileValidator::check($path, $new, !$isUser);
                if ($errs !== []) {
                    $reject($path, $kind, implode(' ', $errs));
                    continue;
                }
                $old = $state[$k]['old'];
                if (!$isUser && $old !== null && strlen($old) > 2000 && strlen($new) < 0.4 * strlen($old)) {
                    $reject($path, $kind, 'Sovrascrittura sospetta: il nuovo contenuto e\' molto piu\' corto dell\'attuale (' . strlen($new) . ' contro ' . strlen($old) . ' byte). Per modifiche parziali usa una PATCH; per sostituire davvero il file riconsegnalo completo.');
                    continue;
                }
                $state[$k]['content'] = $new;
                $state[$k]['op'] = $state[$k]['exists'] || $state[$k]['op'] === 'CREATE' ? ($state[$k]['op'] === 'CREATE' ? 'CREATE' : 'UPDATE') : 'CREATE';
            } elseif ($kind === 'patch') {
                if (!$isUser && !in_array('workspace.write', $perms, true)) {
                    $reject($path, $kind, 'L\'agente non ha il permesso workspace.write.');
                    continue;
                }
                $content = $state[$k]['content'];
                if ($content === null) {
                    $reject($path, $kind, 'Il file non esiste: usa "@@@ FILE" per crearlo.');
                    continue;
                }
                $bad = null;
                foreach ((array) $op['edits'] as $i => $e) {
                    $count = substr_count($content, (string) $e['find']);
                    if ($count === 0) {
                        $bad = 'Modifica ' . ($i + 1) . ': il testo da sostituire non e\' stato trovato (il file e\' cambiato o il testo non coincide esattamente).';
                        break;
                    }
                    if ($count > 1) {
                        $bad = 'Modifica ' . ($i + 1) . ": il testo da sostituire compare {$count} volte: la patch e' ambigua, includi piu' righe di contesto.";
                        break;
                    }
                    $pos = (int) strpos($content, (string) $e['find']);
                    $content = substr_replace($content, (string) $e['replace'], $pos, strlen((string) $e['find']));
                }
                if ($bad !== null) {
                    $reject($path, $kind, $bad);
                    continue;
                }
                $errs = FileValidator::check($path, $content, !$isUser);
                if ($errs !== []) {
                    $reject($path, $kind, 'Dopo la patch: ' . implode(' ', $errs));
                    continue;
                }
                $state[$k]['content'] = $content;
                $state[$k]['op'] = $state[$k]['op'] === 'CREATE' ? 'CREATE' : 'PATCH';
            } elseif ($kind === 'delete') {
                if (!$isUser && !in_array('workspace.delete', $perms, true)) {
                    $reject($path, $kind, 'L\'agente non ha il permesso workspace.delete (azione distruttiva).');
                    continue;
                }
                if ($state[$k]['content'] === null) {
                    $reject($path, $kind, 'Il file non esiste.');
                    continue;
                }
                $state[$k]['content'] = null;
                $state[$k]['op'] = 'DELETE';
            } else {
                $reject($path, $kind, 'Operazione sconosciuta.');
            }
        }

        $meta = ['project_id' => $projectId, 'task_id' => $actor['task_id'] ?? null, 'agent_id' => $actor['agent_id'] ?? null, 'user_id' => $actor['user_id'] ?? null];
        if ($rejected !== []) {
            foreach ($rejected as $r) {
                $this->logOp($meta, strtoupper($r['op']), $r['path'], 'REJECTED', $r['reason']);
            }
            return ['applied' => [], 'rejected' => $rejected];
        }

        // Limiti del progetto.
        $changed = array_filter($state, static fn(array $s): bool => $s['op'] !== null && $s['content'] !== $s['old']);
        $totals = Database::fetchOne('SELECT COUNT(*) AS n, COALESCE(SUM(size_bytes), 0) AS b FROM workspace_files WHERE project_id = ? AND is_deleted = 0', [$projectId]) ?? ['n' => 0, 'b' => 0];
        $files = (int) $totals['n'];
        $bytes = (int) $totals['b'];
        foreach ($changed as $s) {
            $files += ($s['old'] === null ? 1 : 0) - ($s['content'] === null ? 1 : 0);
            $bytes += strlen((string) $s['content']) - strlen((string) $s['old']);
        }
        if ($files > self::MAX_FILES || $bytes > self::MAX_PROJECT_BYTES) {
            $msg = 'Limiti del workspace superati (max ' . self::MAX_FILES . ' file e ' . intdiv(self::MAX_PROJECT_BYTES, 1048576) . ' MB per progetto).';
            $this->logOp($meta, 'BATCH', '-', 'REJECTED', $msg);
            return ['applied' => [], 'rejected' => [['path' => '-', 'op' => 'batch', 'reason' => $msg]]];
        }
        if ($changed === []) {
            return ['applied' => [], 'rejected' => []];
        }

        // 1) staging  2) database (transazione)  3) promozione su disco
        $stageDir = self::projectDir($projectId) . '/staging/' . bin2hex(random_bytes(6));
        if (!@mkdir($stageDir, 0775, true) && !is_dir($stageDir)) {
            throw new HttpException(500, 'Impossibile creare la cartella di staging.', 'FILESYSTEM_ERROR', 'FILESYSTEM_ERROR');
        }
        $staged = [];
        foreach ($changed as $k => $s) {
            if ($s['content'] === null) {
                continue;
            }
            $tmp = $stageDir . '/' . count($staged) . '.tmp';
            if (@file_put_contents($tmp, $s['content'], LOCK_EX) === false) {
                $this->cleanup($stageDir);
                throw new HttpException(500, 'Scrittura nello staging non riuscita.', 'FILESYSTEM_ERROR', 'FILESYSTEM_ERROR');
            }
            $staged[$k] = $tmp;
        }

        $applied = [];
        Database::transaction(function () use ($projectId, $changed, $actor, $meta, &$applied): void {
            foreach ($changed as $s) {
                $applied[] = $this->commitVersion($projectId, $s, $actor);
                $this->logOp($meta, (string) $s['op'], $s['path'], 'APPLIED', null);
            }
        });

        $src = self::sourceDir($projectId);
        foreach ($changed as $k => $s) {
            $final = $src . '/' . $s['path'];
            if ($s['content'] === null) {
                @unlink($final);
                continue;
            }
            $dir = dirname($final);
            if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
                Logger::error('Workspace: cartella non creata', ['path' => $s['path']], 'workspace', 'FILESYSTEM_ERROR');
                continue;
            }
            if (!@rename($staged[$k], $final)) {
                if (!@copy($staged[$k], $final)) {
                    Logger::error('Workspace: promozione su disco non riuscita (la versione e\' salva nel database: usa Sincronizza)', ['path' => $s['path']], 'workspace', 'FILESYSTEM_ERROR');
                }
            }
        }
        $this->cleanup($stageDir);
        return ['applied' => $applied, 'rejected' => []];
    }

    /** @param array<string,mixed> $s @param array<string,mixed> $actor @return array<string,mixed> */
    private function commitVersion(int $projectId, array $s, array $actor): array
    {
        $isDelete = $s['content'] === null;
        $content = $isDelete ? (string) $s['old'] : (string) $s['content'];
        $sha = hash('sha256', $content);
        $fileId = $s['file_id'] !== null ? (int) $s['file_id'] : null;
        if ($fileId === null) {
            $fileId = Database::insert('INSERT INTO workspace_files (project_id, path, sha256, size_bytes) VALUES (?, ?, ?, ?)', [$projectId, $s['path'], $sha, strlen($content)]);
        }
        $no = (int) Database::fetchValue('SELECT COALESCE(MAX(version_no), 0) + 1 FROM file_versions WHERE file_id = ?', [$fileId]);
        $vid = Database::insert(
            'INSERT INTO file_versions (file_id, version_no, content, sha256, size_bytes, operation, author_type, agent_id, user_id, task_id, message) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [$fileId, $no, $content, $sha, strlen($content), $s['op'], $actor['type'] ?? 'system', $actor['agent_id'] ?? null, $actor['user_id'] ?? null, $actor['task_id'] ?? null, isset($actor['message']) ? mb_substr((string) $actor['message'], 0, 255) : null]
        );
        Database::execute('UPDATE workspace_files SET current_version_id = ?, sha256 = ?, size_bytes = ?, is_deleted = ? WHERE id = ?', [$vid, $sha, strlen($content), $isDelete ? 1 : 0, $fileId]);
        return ['path' => $s['path'], 'op' => $s['op'], 'version_no' => $no, 'size' => strlen($content), 'file_id' => $fileId];
    }

    /** @param array<string,mixed> $meta */
    private function logOp(array $meta, string $op, string $path, string $status, ?string $detail): void
    {
        Database::execute(
            'INSERT INTO file_operations (project_id, task_id, agent_id, user_id, operation, path, status, detail) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$meta['project_id'], $meta['task_id'], $meta['agent_id'], $meta['user_id'], mb_substr($op, 0, 16), mb_substr($path, 0, 255), $status, $detail === null ? null : mb_substr($detail, 0, 500)]
        );
    }

    private function cleanup(string $dir): void
    {
        foreach (glob($dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($dir);
    }

    // ------------------------------------------------------------------ azioni dell'utente

    /** @return array<string,mixed> */
    public function userWrite(int $projectId, string $path, string $content, int $userId, ?string $message = null): array
    {
        $r = $this->apply($projectId, [['op' => 'write', 'path' => $path, 'content' => str_replace("\r\n", "\n", $content)]], ['type' => 'user', 'user_id' => $userId, 'message' => $message ?: 'Modifica manuale']);
        if ($r['rejected'] !== []) {
            throw new HttpException(422, 'Salvataggio rifiutato: ' . $r['rejected'][0]['reason'], 'WORKSPACE_REJECTED', 'VALIDATION_ERROR');
        }
        return $r['applied'][0] ?? ['path' => $path, 'op' => 'UPDATE', 'version_no' => null, 'note' => 'Nessuna differenza: nessuna nuova versione.'];
    }

    public function userDelete(int $fileId, int $userId): void
    {
        $f = $this->file($fileId) ?? throw new HttpException(404, 'File non trovato.', 'NOT_FOUND');
        $r = $this->apply((int) $f['project_id'], [['op' => 'delete', 'path' => $f['path']]], ['type' => 'user', 'user_id' => $userId, 'message' => 'Eliminato dall\'utente']);
        if ($r['rejected'] !== []) {
            throw new HttpException(422, $r['rejected'][0]['reason'], 'WORKSPACE_REJECTED', 'VALIDATION_ERROR');
        }
    }

    /** Ripristina una versione precedente creando una NUOVA versione (la cronologia non si perde). */
    public function restore(int $fileId, int $versionNo, int $userId): array
    {
        $f = $this->file($fileId) ?? throw new HttpException(404, 'File non trovato.', 'NOT_FOUND');
        $v = Database::fetchOne('SELECT content FROM file_versions WHERE file_id = ? AND version_no = ?', [$fileId, $versionNo]) ?? throw new HttpException(404, 'Versione non trovata.', 'NOT_FOUND');
        $pid = (int) $f['project_id'];
        $this->ensureProject($pid);
        $errs = FileValidator::check((string) $f['path'], (string) $v['content'], false);
        if ($errs !== []) {
            throw new HttpException(422, 'La versione non e\' ripristinabile: ' . implode(' ', $errs), 'WORKSPACE_REJECTED', 'VALIDATION_ERROR');
        }
        return $this->forceVersion($pid, $f, (string) $v['content'], 'RESTORE', $userId, "Ripristinata la versione {$versionNo}");
    }

    /** Registra come nuova versione il contenuto presente su disco (se il file e' stato modificato a mano). */
    public function sync(int $fileId, int $userId): array
    {
        $f = $this->file($fileId) ?? throw new HttpException(404, 'File non trovato.', 'NOT_FOUND');
        $disk = self::sourceDir((int) $f['project_id']) . '/' . $f['path'];
        if (!is_file($disk)) {
            throw new HttpException(409, 'Il file non esiste su disco.', 'NOT_ON_DISK');
        }
        $content = (string) file_get_contents($disk);
        $errs = FileValidator::check((string) $f['path'], $content, false);
        if ($errs !== []) {
            throw new HttpException(422, 'Il file su disco non e\' valido: ' . implode(' ', $errs), 'WORKSPACE_REJECTED', 'VALIDATION_ERROR');
        }
        return $this->forceVersion((int) $f['project_id'], $f, str_replace("\r\n", "\n", $content), 'SYNC', $userId, 'Modifica manuale su disco registrata');
    }

    /** @param array<string,mixed> $f @return array<string,mixed> */
    private function forceVersion(int $pid, array $f, string $content, string $op, int $userId, string $msg): array
    {
        $lock = 'aish_ws_' . $pid;
        Database::fetchValue('SELECT GET_LOCK(?, 20)', [$lock]);
        try {
            $res = Database::transaction(fn(): array => $this->commitVersion($pid, ['path' => $f['path'], 'file_id' => $f['id'], 'op' => $op, 'content' => $content, 'old' => null], ['type' => 'user', 'user_id' => $userId, 'message' => $msg]));
            $final = self::sourceDir($pid) . '/' . $f['path'];
            @mkdir(dirname($final), 0775, true);
            file_put_contents($final, $content, LOCK_EX);
            $this->logOp(['project_id' => $pid, 'task_id' => null, 'agent_id' => null, 'user_id' => $userId], $op, (string) $f['path'], 'APPLIED', $msg);
            return $res;
        } finally {
            Database::fetchValue('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    // ------------------------------------------------------------------ esportazione e pulizia

    /** Crea uno ZIP con i file attuali. Restituisce il percorso del file temporaneo (da cancellare dopo l'uso). */
    public function exportZip(int $projectId): string
    {
        if (!class_exists(\ZipArchive::class)) {
            throw new HttpException(409, 'L\'estensione PHP "zip" non e\' attiva: abilita extension=zip in php.ini oppure scarica i file uno per uno.', 'ZIP_UNAVAILABLE');
        }
        $dir = BASE_PATH . '/storage/temporary';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $tmp = $dir . '/export-' . bin2hex(random_bytes(6)) . '.zip';
        $zip = new \ZipArchive();
        if ($zip->open($tmp, \ZipArchive::CREATE) !== true) {
            throw new HttpException(500, 'Impossibile creare lo ZIP.', 'FILESYSTEM_ERROR', 'FILESYSTEM_ERROR');
        }
        foreach (Database::fetchAll('SELECT f.path, v.content FROM workspace_files f JOIN file_versions v ON v.id = f.current_version_id WHERE f.project_id = ? AND f.is_deleted = 0', [$projectId]) as $r) {
            $zip->addFromString((string) $r['path'], (string) $r['content']);
        }
        $zip->close();
        return $tmp;
    }

    /** Elimina la cartella del progetto (solo dentro workspace/). */
    public function destroyProject(int $projectId): void
    {
        $dir = self::projectDir($projectId);
        $real = realpath($dir);
        $root = realpath(self::root());
        if ($real === false || $root === false || !str_starts_with($real, $root . DIRECTORY_SEPARATOR) || basename($real) !== 'project-' . $projectId) {
            return;
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($real, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($real);
    }
}
