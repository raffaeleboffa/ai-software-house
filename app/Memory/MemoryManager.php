<?php
declare(strict_types=1);

namespace App\Memory;

use App\Agents\AgentManager;
use App\Core\Database;
use App\Core\HttpException;

/** Memoria a tre livelli (agente, progetto, azienda) con recupero selettivo. */
final class MemoryManager
{
    public const KINDS = [
        'agent' => ['preference', 'skill', 'decision', 'procedure', 'error', 'lesson'],
        'project' => ['requirement', 'architecture', 'decision', 'structure', 'dependency', 'convention', 'status', 'issue'],
        'company' => ['standard', 'procedure', 'best_practice', 'template', 'config', 'experience'],
    ];

    private const WRITE_PERMISSION = ['agent' => 'memory.write.agent', 'project' => 'memory.write.project', 'company' => 'memory.write.company'];

    public function __construct(
        private readonly MemoryRepository $repo = new MemoryRepository(),
        private readonly AgentManager $agents = new AgentManager(),
    ) {
    }

    /**
     * @param array<string,mixed> $in
     * @param array{user_id?:?int,user_role?:?string,agent_id?:?int,task_id?:?int} $actor chi scrive: un utente oppure un agente
     */
    public function remember(array $in, array $actor): int
    {
        $d = $this->validate($in);
        $this->authorizeWrite($d['scope'], $d['scope_id'], $actor);
        $id = $this->repo->create($d + [
            'source_agent_id' => $actor['agent_id'] ?? null, 'source_task_id' => $actor['task_id'] ?? null, 'created_by_user' => $actor['user_id'] ?? null,
        ]);
        return $id;
    }

    /** @param array<string,mixed> $in @param array<string,mixed> $actor */
    public function update(int $id, array $in, array $actor): void
    {
        $cur = $this->repo->find($id) ?? throw new HttpException(404, 'Voce di memoria non trovata.', 'NOT_FOUND');
        $this->authorizeWrite((string) $cur['scope'], $cur['scope_id'] !== null ? (int) $cur['scope_id'] : null, $actor);
        $d = $this->validate(['scope' => $cur['scope'], 'scope_id' => $cur['scope_id']] + $in + ['kind' => $cur['kind'], 'title' => $cur['title'], 'content' => $cur['content'], 'tags' => $cur['tags'], 'importance' => $cur['importance']]);
        $upd = ['kind' => $d['kind'], 'title' => $d['title'], 'content' => $d['content'], 'tags' => $d['tags'], 'importance' => $d['importance']];
        if (array_key_exists('is_active', $in)) {
            $upd['is_active'] = (bool) $in['is_active'];
        }
        $this->repo->update($id, $upd);
    }

    /** Archivia (non cancella): la storia delle decisioni resta consultabile. */
    public function archive(int $id, array $actor): void
    {
        $cur = $this->repo->find($id) ?? throw new HttpException(404, 'Voce di memoria non trovata.', 'NOT_FOUND');
        $this->authorizeWrite((string) $cur['scope'], $cur['scope_id'] !== null ? (int) $cur['scope_id'] : null, $actor);
        $this->repo->update($id, ['is_active' => false]);
    }

    public function link(int $from, int $to, string $relation, array $actor): void
    {
        $a = $this->repo->find($from) ?? throw new HttpException(404, 'Voce di memoria non trovata.', 'NOT_FOUND');
        $this->repo->find($to) ?? throw new HttpException(404, 'Voce di memoria non trovata.', 'NOT_FOUND');
        $this->authorizeWrite((string) $a['scope'], $a['scope_id'] !== null ? (int) $a['scope_id'] : null, $actor);
        if ($from === $to || !preg_match('/^[a-z_]{3,32}$/', $relation)) {
            throw new HttpException(422, 'Collegamento non valido.', 'VALIDATION_FAILED', 'VALIDATION_ERROR');
        }
        $this->repo->link($from, $to, $relation);
    }

    /**
     * Recupero selettivo per un task. Non reinvia mai tutta la memoria: solo le voci pertinenti,
     * entro numero e budget di caratteri.
     *
     * @return array{entries:list<array<string,mixed>>,keywords:list<string>}
     */
    public function retrieve(?int $agentId, ?int $projectId, string $query, int $topK, int $charBudget, bool $markUsed = false): array
    {
        if ($topK <= 0 || $charBudget <= 0) {
            return ['entries' => [], 'keywords' => []];
        }
        $kw = MemoryRanker::keywords($query);
        $now = time();
        $ranked = MemoryRanker::rank($this->repo->candidates($agentId, $projectId, $kw), $query, $now, $agentId, $projectId);
        $picked = MemoryRanker::select($ranked, $topK, $charBudget);

        // Espansione a 1 salto: voci collegate a quelle scelte, solo se resta budget.
        if ($picked !== [] && count($picked) < $topK) {
            $have = array_map(static fn(array $e): int => (int) $e['id'], $picked);
            $extra = array_filter($this->repo->related($have), static fn(array $e): bool => !in_array((int) $e['id'], $have, true));
            $ranked2 = MemoryRanker::rank(array_values($extra), $query . ' ' . implode(' ', $kw), $now, $agentId, $projectId);
            $usedChars = array_sum(array_map(static fn(array $e): int => mb_strlen((string) $e['title']) + mb_strlen((string) $e['excerpt']) + 24, $picked));
            foreach (MemoryRanker::select($ranked2, $topK - count($picked), max(0, $charBudget - $usedChars)) as $e) {
                $picked[] = $e;
            }
        }
        if ($markUsed) {
            $this->repo->touch(array_map(static fn(array $e): int => (int) $e['id'], $picked));
        }
        return ['entries' => $picked, 'keywords' => $kw];
    }

    /** @param list<array<string,mixed>> $entries voci effettivamente inviate al modello */
    public function markUsed(array $entries): void
    {
        $this->repo->touch(array_map(static fn(array $e): int => (int) $e['id'], $entries));
    }

    /** @param array<string,mixed> $actor */
    private function authorizeWrite(string $scope, ?int $scopeId, array $actor): void
    {
        $agentId = $actor['agent_id'] ?? null;
        if ($agentId !== null) {
            if (!$this->agents->can((int) $agentId, self::WRITE_PERMISSION[$scope])) {
                throw new HttpException(403, 'L\'agente non ha il permesso ' . self::WRITE_PERMISSION[$scope] . '.', 'FORBIDDEN', 'SECURITY_ERROR');
            }
            if ($scope === 'agent' && $scopeId !== (int) $agentId) {
                throw new HttpException(403, 'Un agente puo\' scrivere solo nella propria memoria individuale.', 'FORBIDDEN', 'SECURITY_ERROR');
            }
            return;
        }
        $role = (string) ($actor['user_role'] ?? '');
        if (!in_array($role, ['admin', 'operator'], true) || ($scope === 'company' && $role !== 'admin')) {
            throw new HttpException(403, 'Permessi insufficienti per questo ambito di memoria.', 'FORBIDDEN', 'SECURITY_ERROR');
        }
    }

    /** @param array<string,mixed> $in @return array<string,mixed> */
    private function validate(array $in): array
    {
        $e = [];
        $scope = $in['scope'] ?? null;
        if (!is_string($scope) || !isset(self::KINDS[$scope])) {
            throw new HttpException(422, 'Dati non validi.', 'VALIDATION_FAILED', 'VALIDATION_ERROR', [], ['scope' => 'Valori: agent, project, company.']);
        }
        $scopeId = null;
        if ($scope === 'company') {
            $scopeId = null;
        } elseif (!is_numeric($in['scope_id'] ?? null) || (int) $in['scope_id'] < 1) {
            $e['scope_id'] = 'Obbligatorio per questo ambito.';
        } else {
            $scopeId = (int) $in['scope_id'];
            if ($scope === 'agent' && (int) Database::fetchValue('SELECT COUNT(*) FROM agents WHERE id = ?', [$scopeId]) === 0) {
                $e['scope_id'] = 'Agente inesistente.';
            }
        }
        $kind = $in['kind'] ?? null;
        if (!is_string($kind) || !in_array($kind, self::KINDS[$scope], true)) {
            $e['kind'] = 'Tipi ammessi: ' . implode(', ', self::KINDS[$scope]);
        }
        $title = is_string($in['title'] ?? null) ? trim($in['title']) : '';
        if (mb_strlen($title) < 3 || mb_strlen($title) > 190) {
            $e['title'] = 'Da 3 a 190 caratteri.';
        }
        $content = is_string($in['content'] ?? null) ? trim($in['content']) : '';
        if (mb_strlen($content) < 3 || mb_strlen($content) > 4000) {
            $e['content'] = 'Da 3 a 4000 caratteri.';
        }
        $tags = $in['tags'] ?? null;
        if (is_string($tags)) {
            $tags = explode(',', $tags);
        }
        $cleanTags = [];
        foreach ((array) $tags as $t) {
            $t = is_string($t) ? trim($t) : '';
            if ($t !== '' && mb_strlen($t) <= 30) {
                $cleanTags[] = mb_strtolower($t);
            }
        }
        $tagStr = implode(',', array_slice(array_unique($cleanTags), 0, 10));
        if (mb_strlen($tagStr) > 255) {
            $e['tags'] = 'Troppi tag.';
        }
        $imp = $in['importance'] ?? 3;
        if (!is_numeric($imp) || (int) $imp < 1 || (int) $imp > 5) {
            $e['importance'] = 'Da 1 a 5 (5 = sempre incluso nel contesto).';
        }
        if ($e !== []) {
            throw new HttpException(422, 'Dati non validi.', 'VALIDATION_FAILED', 'VALIDATION_ERROR', [], $e);
        }
        return ['scope' => $scope, 'scope_id' => $scopeId, 'kind' => $kind, 'title' => $title, 'content' => $content, 'tags' => $tagStr === '' ? null : $tagStr, 'importance' => (int) $imp];
    }
}
