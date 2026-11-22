<?php
declare(strict_types=1);

namespace App\Agents;

use App\Core\Config;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\Logger;
use App\Providers\ProviderRepository;

/** Creazione, modifica, attivazione e permessi degli agenti. */
final class AgentManager
{
    private const PURPOSES = ['general', 'code', 'reasoning', 'fast'];

    public function __construct(
        private readonly AgentRepository $repo = new AgentRepository(),
        private readonly ProviderRepository $providers = new ProviderRepository(),
    ) {
    }

    /** @return array{roles_added:int,agents_added:int} aggiunge solo i ruoli/agenti predefiniti mancanti */
    public function seedDefaults(?int $userId = null): array
    {
        $roles = 0;
        $agents = 0;
        $provider = $this->providers->providers()[0] ?? null;
        if ($provider === null) {
            throw new HttpException(409, 'Nessun provider AI configurato.', 'NO_PROVIDER');
        }
        foreach ((array) Config::get('agents.roles', []) as $slug => $def) {
            $role = $this->repo->roleBySlug($slug);
            if ($role === null) {
                $this->repo->createRole(['slug' => $slug, 'name' => $def['name'], 'description' => $def['description'], 'priority' => $def['priority'],
                    'purpose' => $def['purpose'], 'prompt' => $def['prompt'], 'competencies' => $def['competencies'], 'permissions' => $def['permissions'],
                    'temperature' => $def['temperature'], 'max_output' => $def['max_output']]);
                $role = $this->repo->roleBySlug($slug);
                $roles++;
            }
            $exists = (int) Database::fetchValue('SELECT COUNT(*) FROM agents WHERE role_id = ?', [(int) $role['id']]);
            if ($exists === 0) {
                $this->repo->create(
                    ['role_id' => (int) $role['id'], 'name' => $def['agent_name'], 'slug' => $this->uniqueSlug($def['agent_name']), 'description' => $def['description'],
                        'system_prompt' => $def['prompt'], 'competencies' => $def['competencies']],
                    ['provider_id' => (int) $provider['id'], 'model_row_id' => null, 'preferred_purpose' => $def['purpose'], 'temperature' => $def['temperature'],
                        'max_output_tokens' => $def['max_output'], 'token_budget_task' => null, 'memory_top_k' => 6, 'memory_char_budget' => 2500],
                    $def['permissions'],
                    $userId
                );
                $agents++;
            }
        }
        if ($roles + $agents > 0) {
            Logger::info('Agenti predefiniti aggiunti', ['roles' => $roles, 'agents' => $agents], 'agents');
        }
        return ['roles_added' => $roles, 'agents_added' => $agents];
    }

    /** @param array<string,mixed> $in @return int id */
    public function create(array $in, ?int $userId): int
    {
        $v = $this->validate($in, null);
        $role = $this->repo->role($v['agent']['role_id']);
        if ($role === null) {
            throw new HttpException(422, 'Dati non validi.', 'VALIDATION_FAILED', 'VALIDATION_ERROR', [], ['role_id' => 'Ruolo inesistente.']);
        }
        $a = $v['agent'] + [
            'description' => $role['description'], 'system_prompt' => $role['default_prompt'], 'competencies' => $role['default_competencies'],
        ];
        $a['slug'] = $this->uniqueSlug($a['name']);
        $provider = $this->providers->providers()[0] ?? null;
        $c = $v['config'] + [
            'provider_id' => (int) ($provider['id'] ?? 0), 'model_row_id' => null, 'preferred_purpose' => $role['default_purpose'],
            'temperature' => $role['default_temperature'], 'max_output_tokens' => $role['default_max_output'], 'token_budget_task' => null,
            'memory_top_k' => 6, 'memory_char_budget' => 2500,
        ];
        $id = $this->repo->create($a, $c, $v['permissions'] ?? $role['default_permissions'], $userId);
        $this->repo->logActivity($id, 'AGENT_CREATED', 'Agente creato.');
        Logger::info('Agente creato', ['agent_id' => $id, 'user_id' => $userId], 'agents');
        return $id;
    }

    /** @param array<string,mixed> $in */
    public function update(int $id, array $in, ?int $userId): void
    {
        $cur = $this->repo->full($id) ?? throw new HttpException(404, 'Agente non trovato.', 'NOT_FOUND');
        $v = $this->validate($in, $id);
        $agent = $v['agent'];
        unset($agent['role_id']); // il ruolo non cambia dopo la creazione
        if (isset($agent['name']) && $agent['name'] !== $cur['name']) {
            $agent['slug'] = $this->uniqueSlug($agent['name'], $id);
        }
        $this->repo->update($id, $agent, $v['config'], $v['permissions']);
        if (array_key_exists('is_active', $in)) {
            $this->repo->setActive($id, (bool) $in['is_active']);
        }
        $this->repo->logActivity($id, 'CONFIG_CHANGED', 'Configurazione modificata.');
        Logger::info('Agente modificato', ['agent_id' => $id, 'user_id' => $userId, 'permissions_changed' => $v['permissions'] !== null], 'agents', 'SECURITY_ERROR');
    }

    public function can(int $agentId, string $permission): bool
    {
        return $this->repo->hasPermission($agentId, $permission);
    }

    /** @return array<string,string> */
    public static function permissionCatalog(): array
    {
        return (array) Config::get('agents.permissions', []);
    }

    /**
     * @param array<string,mixed> $in
     * @return array{agent:array<string,mixed>,config:array<string,mixed>,permissions:?list<string>}
     */
    private function validate(array $in, ?int $existingId): array
    {
        $e = [];
        $agent = [];
        $config = [];
        $creating = $existingId === null;

        if ($creating || array_key_exists('name', $in)) {
            $n = is_string($in['name'] ?? null) ? trim($in['name']) : '';
            if (mb_strlen($n) < 2 || mb_strlen($n) > 80) {
                $e['name'] = 'Da 2 a 80 caratteri.';
            } else {
                $agent['name'] = $n;
            }
        }
        if ($creating) {
            $rid = $in['role_id'] ?? null;
            if (!is_numeric($rid) || (int) $rid < 1) {
                $e['role_id'] = 'Ruolo obbligatorio.';
            } else {
                $agent['role_id'] = (int) $rid;
            }
        }
        if (array_key_exists('description', $in)) {
            $d = is_string($in['description']) ? trim($in['description']) : '';
            if (mb_strlen($d) > 500) {
                $e['description'] = 'Massimo 500 caratteri.';
            } else {
                $agent['description'] = $d === '' ? null : $d;
            }
        }
        if (array_key_exists('system_prompt', $in)) {
            $p = is_string($in['system_prompt']) ? trim($in['system_prompt']) : '';
            if (mb_strlen($p) < 20 || mb_strlen($p) > 20000) {
                $e['system_prompt'] = 'Da 20 a 20000 caratteri.';
            } else {
                $agent['system_prompt'] = $p;
            }
        }
        if (array_key_exists('competencies', $in)) {
            $list = is_array($in['competencies']) ? $in['competencies'] : [];
            $clean = [];
            foreach ($list as $c) {
                if (is_string($c) && trim($c) !== '' && mb_strlen($c) <= 60) {
                    $clean[] = trim($c);
                }
            }
            if (count($clean) > 20) {
                $e['competencies'] = 'Massimo 20 competenze.';
            } else {
                $agent['competencies'] = array_values(array_unique($clean));
            }
        }

        $permissions = null;
        if (array_key_exists('permissions', $in)) {
            $catalog = self::permissionCatalog();
            $permissions = [];
            foreach ((array) $in['permissions'] as $perm) {
                if (!is_string($perm) || !isset($catalog[$perm])) {
                    $e['permissions'] = 'Permesso sconosciuto: ' . (is_string($perm) ? $perm : '?');
                    break;
                }
                $permissions[] = $perm;
            }
        }

        $cfg = is_array($in['config'] ?? null) ? $in['config'] : [];
        if (array_key_exists('model_row_id', $cfg)) {
            if ($cfg['model_row_id'] === null || $cfg['model_row_id'] === '') {
                $config['model_row_id'] = null;
            } else {
                $m = $this->providers->model((int) $cfg['model_row_id']);
                if ($m === null) {
                    $e['model_row_id'] = 'Modello inesistente.';
                } else {
                    $config['model_row_id'] = (int) $m['id'];
                    $config['provider_id'] = (int) $m['provider_id'];
                }
            }
        }
        if (array_key_exists('preferred_purpose', $cfg)) {
            if (in_array($cfg['preferred_purpose'], self::PURPOSES, true)) {
                $config['preferred_purpose'] = $cfg['preferred_purpose'];
            } else {
                $e['preferred_purpose'] = 'Valori: ' . implode(', ', self::PURPOSES);
            }
        }
        if (array_key_exists('temperature', $cfg)) {
            if (is_numeric($cfg['temperature']) && (float) $cfg['temperature'] >= 0 && (float) $cfg['temperature'] <= 2) {
                $config['temperature'] = round((float) $cfg['temperature'], 2);
            } else {
                $e['temperature'] = 'Valore ammesso: 0-2.';
            }
        }
        foreach (['max_output_tokens' => [64, 64000, false], 'token_budget_task' => [500, 2000000, true], 'memory_top_k' => [0, 20, false], 'memory_char_budget' => [0, 20000, false]] as $k => [$min, $max, $nullable]) {
            if (!array_key_exists($k, $cfg)) {
                continue;
            }
            if ($nullable && ($cfg[$k] === null || $cfg[$k] === '')) {
                $config[$k] = null;
            } elseif (is_numeric($cfg[$k]) && (int) $cfg[$k] >= $min && (int) $cfg[$k] <= $max) {
                $config[$k] = (int) $cfg[$k];
            } else {
                $e[$k] = "Valore ammesso: {$min}-{$max}.";
            }
        }

        if ($e !== []) {
            throw new HttpException(422, 'Dati non validi.', 'VALIDATION_FAILED', 'VALIDATION_ERROR', [], $e);
        }
        return ['agent' => $agent, 'config' => $config, 'permissions' => $permissions];
    }

    public function uniqueSlug(string $name, ?int $exceptId = null): string
    {
        $base = self::slugify($name);
        $slug = $base;
        for ($i = 2; $this->repo->slugExists($slug, $exceptId); $i++) {
            $slug = $base . '-' . $i;
        }
        return $slug;
    }

    public static function slugify(string $s): string
    {
        $s = mb_strtolower(trim($s));
        $s = strtr($s, ['à' => 'a', 'è' => 'e', 'é' => 'e', 'ì' => 'i', 'ò' => 'o', 'ù' => 'u']);
        $s = trim((string) preg_replace('/[^a-z0-9]+/', '-', $s), '-');
        return $s === '' ? 'agente' : substr($s, 0, 80);
    }
}
