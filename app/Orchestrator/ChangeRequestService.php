<?php
declare(strict_types=1);

namespace App\Orchestrator;

use App\Agents\AgentRunner;
use App\Communication\CommunicationManager;
use App\Core\Config;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\Logger;
use App\Notifications\NotificationManager;
use App\TaskEngine\PlanException;
use App\TaskEngine\PlanParser;
use App\TaskEngine\TaskRepository;
use App\Workspace\WorkspaceManager;

/**
 * Richieste di modifica su un progetto (anche concluso): l'utente descrive cosa non va o cosa migliorare, il
 * Project Manager risponde con una domanda oppure con una PROPOSTA di nuovi task che l'utente approva o scarta.
 * Nessun task nasce senza approvazione.
 */
final class ChangeRequestService
{
    public function __construct(
        private readonly TaskRepository $tasks = new TaskRepository(),
        private readonly CommunicationManager $comm = new CommunicationManager(),
        private readonly EventManager $events = new EventManager(),
    ) {
    }

    /** @return array{kind:string,text:?string,proposal_id:?int} kind: proposal | answer | invalid */
    public function request(int $projectId, int $userId, string $message): array
    {
        $message = trim($message);
        if (mb_strlen($message) < 5 || mb_strlen($message) > 5000) {
            throw new HttpException(422, 'Descrivi la modifica (da 5 a 5000 caratteri).', 'VALIDATION_FAILED', 'VALIDATION_ERROR', [], ['message' => 'Lunghezza non valida.']);
        }
        $p = (new ProjectService())->get($projectId);
        $workflow = new WorkflowEngine();
        $pm = $workflow->agentForRole('project_manager');

        $userMsg = $this->comm->send(['type' => 'QUESTION', 'sender' => ['type' => 'user', 'user_id' => $userId], 'recipient' => ['type' => 'agent', 'agent_id' => $pm['id']],
            'project_id' => $projectId, 'visibility' => 'user', 'priority' => 1, 'content' => "[Richiesta di modifica] {$message}"]);

        $roles = Database::fetchAll('SELECT DISTINCT r.slug, r.description FROM agent_roles r JOIN agents a ON a.role_id = r.id WHERE a.is_active = 1 ORDER BY r.id');
        $taskLines = [];
        $existing = [];
        foreach ($this->tasks->listForProject($projectId) as $t) {
            $existing[] = (int) $t['number'];
            $taskLines[] = "#{$t['number']} {$t['title']} [{$t['phase']}] - {$t['agent_name']} - {$t['status']}"
                . ($t['last_error'] && in_array($t['status'], ['BLOCKED', 'FAILED'], true) ? ' (' . mb_substr((string) $t['last_error'], 0, 160) . ')' : '');
        }
        $wf = (array) Config::get('workflow');
        $prompt = "# Richiesta di modifica sul progetto \"{$p['name']}\"\n\n## Richiesta originale del progetto\n" . mb_substr((string) $p['brief'], 0, 3000)
            . "\n\n## Stato: {$p['status']}, fase: {$p['phase']}\n" . ($p['plan_summary'] ? 'Piano: ' . $p['plan_summary'] . "\n" : '')
            . "\n## Task esistenti (stato reale)\n" . ($taskLines === [] ? '(nessuno)' : implode("\n", array_slice($taskLines, 0, 80)))
            . "\n\n## File nel workspace\n" . (new WorkspaceManager())->treeText($projectId, 80)
            . "\n\n## Richiesta dell'utente\n{$message}"
            . "\n\n## Ruoli disponibili (usa lo slug in \"role\")\n" . implode("\n", array_map(static fn(array $r): string => '- ' . $r['slug'] . ': ' . $r['description'], $roles))
            . "\n\n## Fasi\n" . implode(', ', array_keys((array) $wf['phases']))
            . "\n\n## Cosa devi fare\nSei il Project Manager: traduci la richiesta in lavoro concreto per gli agenti.\n" . $wf['change_format'];

        session_write_close();
        $r = (new AgentRunner())->run($pm['id'], $prompt, ['project_id' => $projectId, 'priority' => 1, 'max_message_chars' => 150000]);
        $text = trim((string) ($r['request']['text'] ?? ''));
        if ($r['request']['status'] !== 'COMPLETED' || $text === '') {
            throw new HttpException(502, 'Il Project Manager non ha risposto: ' . ($r['request']['error_message'] ?? $r['request']['status']), 'PM_NO_ANSWER');
        }

        // Nessun JSON = il PM ha fatto una domanda (o una risposta a parole).
        if (PlanParser::extractJson($text) === null) {
            $this->comm->send(['type' => 'ANSWER', 'sender' => ['type' => 'agent', 'agent_id' => $pm['id']], 'recipient' => ['type' => 'user'], 'project_id' => $projectId,
                'visibility' => 'user', 'parent_id' => $userMsg, 'priority' => 1, 'content' => $text]);
            return ['kind' => 'answer', 'text' => $text, 'proposal_id' => null];
        }

        $slugs = array_map(static fn(array $x): string => (string) $x['slug'], $roles);
        try {
            $plan = PlanParser::parse($text, $slugs, (array) $wf['plan_phases'], [], 20, $existing);
        } catch (PlanException $e) {
            $msg = "Il Project Manager ha prodotto una proposta non valida: {$e->getMessage()}\nRiprova a descrivere la richiesta (anche piu' in breve).";
            $this->comm->send(['type' => 'ANSWER', 'sender' => ['type' => 'agent', 'agent_id' => $pm['id']], 'recipient' => ['type' => 'user'], 'project_id' => $projectId,
                'visibility' => 'user', 'parent_id' => $userMsg, 'content' => $msg]);
            Logger::warning('Proposta del PM non valida', ['project_id' => $projectId, 'errors' => $e->errors], 'change_request', 'AI_OUTPUT_ERROR');
            return ['kind' => 'invalid', 'text' => $msg, 'proposal_id' => null];
        }

        $id = Database::insert(
            'INSERT INTO project_proposals (project_id, request_text, summary, plan_json, created_by) VALUES (?, ?, ?, ?, ?)',
            [$projectId, $message, $plan['summary'], json_encode($plan, JSON_UNESCAPED_UNICODE), $userId]
        );
        $this->comm->send(['type' => 'APPROVAL_REQUEST', 'sender' => ['type' => 'agent', 'agent_id' => $pm['id']], 'recipient' => ['type' => 'user'], 'project_id' => $projectId,
            'visibility' => 'user', 'parent_id' => $userMsg, 'priority' => 1,
            'content' => 'Proposta di modifica (' . count($plan['tasks']) . " task): {$plan['summary']}\nApprovala o scartala dalla sezione «Proposte del Project Manager»."]);
        $this->events->emit('PROPOSAL_READY', 'Proposta del PM per «' . $p['name'] . '»: ' . count($plan['tasks']) . ' task da approvare.', ['project_id' => $projectId]);
        return ['kind' => 'proposal', 'text' => null, 'proposal_id' => $id];
    }

    /** @return list<array<string,mixed>> */
    public function list(int $projectId): array
    {
        $rows = Database::fetchAll('SELECT id, request_text, summary, plan_json, status, created_at, decided_at FROM project_proposals WHERE project_id = ? ORDER BY id DESC LIMIT 30', [$projectId]);
        foreach ($rows as &$r) {
            $plan = json_decode((string) $r['plan_json'], true);
            $r['tasks'] = is_array($plan) ? ($plan['tasks'] ?? []) : [];
            unset($r['plan_json']);
        }
        return $rows;
    }

    /** Approva: crea i task, riapre il progetto se era concluso/annullato. @return int task creati */
    public function approve(int $proposalId, int $userId): int
    {
        $pr = Database::fetchOne('SELECT * FROM project_proposals WHERE id = ?', [$proposalId]) ?? throw new HttpException(404, 'Proposta non trovata.', 'NOT_FOUND');
        if ($pr['status'] !== 'PENDING') {
            throw new HttpException(409, 'La proposta e\' gia\' stata decisa.', 'INVALID_STATE');
        }
        $plan = json_decode((string) $pr['plan_json'], true);
        if (!is_array($plan) || empty($plan['tasks'])) {
            throw new HttpException(500, 'Proposta danneggiata.', 'INTERNAL_ERROR');
        }
        $projects = new ProjectService();
        $pid = (int) $pr['project_id'];
        $created = Database::transaction(function () use ($pr, $plan, $pid, $projects, $userId): int {
            $project = $projects->get($pid);
            $n = (new WorkflowEngine())->applyChange($project, $plan);
            if (in_array($project['status'], ['COMPLETED', 'CANCELLED'], true)) {
                $projects->reopen($pid);
            }
            Database::execute("UPDATE project_proposals SET status = 'APPROVED', decided_by = ?, decided_at = NOW(3) WHERE id = ?", [$userId, (int) $pr['id']]);
            return $n;
        });
        $pm = (new WorkflowEngine())->agentForRole('project_manager');
        $this->comm->send(['type' => 'APPROVAL', 'sender' => ['type' => 'user', 'user_id' => $userId], 'recipient' => ['type' => 'agent', 'agent_id' => $pm['id']], 'project_id' => $pid,
            'visibility' => 'user', 'content' => "Proposta approvata: {$created} task creati."]);
        $this->events->emit('PROPOSAL_APPROVED', "Proposta approvata: {$created} nuovi task.", ['project_id' => $pid]);
        (new NotificationManager())->markRead(['project_id' => $pid, 'types' => ['APPROVAL_PROPOSAL']]);
        return $created;
    }

    public function reject(int $proposalId, int $userId): void
    {
        $pr = Database::fetchOne('SELECT id, project_id, status FROM project_proposals WHERE id = ?', [$proposalId]) ?? throw new HttpException(404, 'Proposta non trovata.', 'NOT_FOUND');
        if ($pr['status'] !== 'PENDING') {
            throw new HttpException(409, 'La proposta e\' gia\' stata decisa.', 'INVALID_STATE');
        }
        Database::execute("UPDATE project_proposals SET status = 'REJECTED', decided_by = ?, decided_at = NOW(3) WHERE id = ?", [$userId, $proposalId]);
        $this->events->emit('PROPOSAL_REJECTED', 'Proposta scartata.', ['project_id' => (int) $pr['project_id']]);
        (new NotificationManager())->markRead(['project_id' => (int) $pr['project_id'], 'types' => ['APPROVAL_PROPOSAL']]);
    }
}
