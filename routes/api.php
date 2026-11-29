<?php
declare(strict_types=1);

use App\Controllers\AgentController;
use App\Controllers\AuthController;
use App\Controllers\DashboardController;
use App\Controllers\EngineController;
use App\Controllers\ExportController;
use App\Controllers\HealthController;
use App\Controllers\MemoryController;
use App\Controllers\NotificationController;
use App\Controllers\MonitorController;
use App\Controllers\PageController;
use App\Controllers\ProviderController;
use App\Controllers\ProjectController;
use App\Controllers\SetupController;
use App\Controllers\SystemController;
use App\Controllers\TaskController;
use App\Controllers\WorkspaceController;
use App\Core\Router;

return static function (Router $router): void {
    // Pagine
    $router->get('/', [PageController::class, 'home']);
    $router->get('/setup', [PageController::class, 'setup']);
    $router->get('/providers', [PageController::class, 'providers']);
    $router->get('/agents', [PageController::class, 'agents']);
    $router->get('/memory', [PageController::class, 'memory']);
    $router->get('/dashboard', [PageController::class, 'dashboard']);
    $router->get('/activity', [PageController::class, 'activity']);
    $router->get('/settings', [PageController::class, 'settings']);
    $router->get('/help', [PageController::class, 'help']);
    $router->get('/files', [PageController::class, 'workspace']);
    $router->get('/projects', [PageController::class, 'projects']);
    $router->get('/projects/{id}', [PageController::class, 'project']);

    // Installazione guidata (attiva solo finche' non esiste un utente)
    $router->get('/api/setup/status', [SetupController::class, 'status']);
    $router->post('/api/setup/install', [SetupController::class, 'install'], ['csrf']);
    $router->post('/api/setup/connect', [SetupController::class, 'connect'], ['csrf']);

    // Salute e autenticazione
    $router->get('/api/health', [HealthController::class, 'show']);
    $router->get('/api/auth/csrf', [AuthController::class, 'csrf']);
    $router->post('/api/auth/login', [AuthController::class, 'login'], ['csrf']);
    $router->post('/api/auth/logout', [AuthController::class, 'logout'], ['auth', 'csrf']);
    $router->get('/api/auth/me', [AuthController::class, 'me'], ['auth']);
    $router->post('/api/auth/password', [AuthController::class, 'password'], ['auth', 'csrf']);

    $router->post('/api/system/migrate', [SystemController::class, 'migrate'], ['auth', 'csrf', 'role:admin']);
    $router->get('/api/system/info', [SystemController::class, 'info'], ['auth', 'role:admin']);
    $router->get('/api/system/logs', [SystemController::class, 'logs'], ['auth', 'role:admin']);
    $router->get('/api/system/logs/{id}', [SystemController::class, 'logDetail'], ['auth', 'role:admin']);
    $router->get('/api/dashboard', [DashboardController::class, 'snapshot'], ['auth', 'role:operator']);
    $router->get('/api/messages', [DashboardController::class, 'messages'], ['auth', 'role:operator']);

    // Provider AI (Fase 2): gestione solo admin, lettura monitor per operator+
    $router->get('/api/providers', [ProviderController::class, 'index'], ['auth', 'role:admin']);
    $router->put('/api/providers/{id}', [ProviderController::class, 'updateProvider'], ['auth', 'csrf', 'role:admin']);
    $router->post('/api/providers/{id}/credentials', [ProviderController::class, 'addCredential'], ['auth', 'csrf', 'role:admin']);
    $router->post('/api/providers/{id}/models/sync', [ProviderController::class, 'syncModels'], ['auth', 'csrf', 'role:admin']);
    $router->post('/api/providers/{id}/test', [ProviderController::class, 'test'], ['auth', 'csrf', 'role:admin']);
    $router->put('/api/credentials/{id}', [ProviderController::class, 'updateCredential'], ['auth', 'csrf', 'role:admin']);
    $router->delete('/api/credentials/{id}', [ProviderController::class, 'deleteCredential'], ['auth', 'csrf', 'role:admin']);
    $router->put('/api/models/{id}', [ProviderController::class, 'updateModel'], ['auth', 'csrf', 'role:admin']);

    $router->get('/api/ai/monitor', [MonitorController::class, 'snapshot'], ['auth', 'role:operator']);
    $router->get('/api/ai/requests', [MonitorController::class, 'requests'], ['auth', 'role:operator']);
    $router->get('/api/ai/requests/{id}', [MonitorController::class, 'request'], ['auth', 'role:operator']);

    // Agenti (Fase 3). Le rotte statiche vengono prima di quelle con {id}.
    $router->get('/api/agents/meta', [AgentController::class, 'meta'], ['auth', 'role:operator']);
    $router->get('/api/agents', [AgentController::class, 'index'], ['auth', 'role:operator']);
    $router->post('/api/agents', [AgentController::class, 'create'], ['auth', 'csrf', 'role:admin']);
    $router->post('/api/agents/seed-defaults', [AgentController::class, 'seedDefaults'], ['auth', 'csrf', 'role:admin']);
    $router->get('/api/agents/{id}', [AgentController::class, 'show'], ['auth', 'role:operator']);
    $router->put('/api/agents/{id}', [AgentController::class, 'update'], ['auth', 'csrf', 'role:admin']);
    $router->get('/api/agents/{id}/preview', [AgentController::class, 'preview'], ['auth', 'role:operator']);
    $router->get('/api/agents/{id}/activity', [AgentController::class, 'activity'], ['auth', 'role:operator']);
    $router->post('/api/agents/{id}/run', [AgentController::class, 'run'], ['auth', 'csrf', 'role:operator']);

    // Memoria (Fase 3)
    $router->get('/api/memory', [MemoryController::class, 'index'], ['auth', 'role:operator']);
    $router->get('/api/memory/retrieve', [MemoryController::class, 'retrieve'], ['auth', 'role:operator']);
    $router->post('/api/memory', [MemoryController::class, 'create'], ['auth', 'csrf', 'role:operator']);
    $router->put('/api/memory/{id}', [MemoryController::class, 'update'], ['auth', 'csrf', 'role:operator']);
    $router->delete('/api/memory/{id}', [MemoryController::class, 'archive'], ['auth', 'csrf', 'role:operator']);
    $router->post('/api/memory/{id}/link', [MemoryController::class, 'link'], ['auth', 'csrf', 'role:operator']);

    // Orchestrazione (Fase 4)
    $router->get('/api/projects', [ProjectController::class, 'index'], ['auth', 'role:operator']);
    $router->post('/api/projects', [ProjectController::class, 'create'], ['auth', 'csrf', 'role:operator']);
    $router->get('/api/projects/{id}', [ProjectController::class, 'show'], ['auth', 'role:operator']);
    $router->post('/api/projects/{id}/approve', [ProjectController::class, 'approve'], ['auth', 'csrf', 'role:operator']);
    $router->post('/api/projects/{id}/pause', [ProjectController::class, 'pause'], ['auth', 'csrf', 'role:operator']);
    $router->post('/api/projects/{id}/resume', [ProjectController::class, 'resume'], ['auth', 'csrf', 'role:operator']);
    $router->post('/api/projects/{id}/cancel', [ProjectController::class, 'cancel'], ['auth', 'csrf', 'role:operator']);
    $router->post('/api/projects/{id}/reopen', [ProjectController::class, 'reopen'], ['auth', 'csrf', 'role:operator']);
    $router->post('/api/projects/{id}/change-request', [ProjectController::class, 'changeRequest'], ['auth', 'csrf', 'role:operator']);
    $router->get('/api/projects/{id}/proposals', [ProjectController::class, 'proposals'], ['auth', 'role:operator']);
    $router->post('/api/proposals/{id}/approve', [ProjectController::class, 'approveProposal'], ['auth', 'csrf', 'role:operator']);
    $router->post('/api/proposals/{id}/reject', [ProjectController::class, 'rejectProposal'], ['auth', 'csrf', 'role:operator']);
    $router->delete('/api/projects/{id}', [ProjectController::class, 'delete'], ['auth', 'csrf', 'role:admin']);
    $router->post('/api/projects/{id}/chat', [ProjectController::class, 'chat'], ['auth', 'csrf', 'role:operator']);
    $router->get('/api/projects/{id}/messages', [ProjectController::class, 'messages'], ['auth', 'role:operator']);
    $router->get('/api/projects/{id}/events', [ProjectController::class, 'events'], ['auth', 'role:operator']);

    $router->post('/api/tasks', [TaskController::class, 'create'], ['auth', 'csrf', 'role:operator']);
    $router->get('/api/tasks/{id}', [TaskController::class, 'show'], ['auth', 'role:operator']);
    $router->put('/api/tasks/{id}', [TaskController::class, 'update'], ['auth', 'csrf', 'role:operator']);
    $router->post('/api/tasks/{id}/retry', [TaskController::class, 'retry'], ['auth', 'csrf', 'role:operator']);
    $router->post('/api/tasks/{id}/cancel', [TaskController::class, 'cancel'], ['auth', 'csrf', 'role:operator']);
    $router->post('/api/tasks/{id}/approve', [TaskController::class, 'approve'], ['auth', 'csrf', 'role:operator']);
    $router->post('/api/tasks/{id}/accept', [TaskController::class, 'accept'], ['auth', 'csrf', 'role:operator']);
    $router->post('/api/tasks/{id}/rerun', [TaskController::class, 'rerun'], ['auth', 'csrf', 'role:operator']);
    $router->post('/api/tasks/{id}/apply-plan', [TaskController::class, 'applyPlan'], ['auth', 'csrf', 'role:operator']);
    $router->post('/api/tasks/{id}/extend-review', [TaskController::class, 'extendReview'], ['auth', 'csrf', 'role:operator']);
    $router->post('/api/tasks/{id}/reject', [TaskController::class, 'reject'], ['auth', 'csrf', 'role:operator']);

    $router->get('/api/engine/status', [EngineController::class, 'status'], ['auth', 'role:operator']);
    $router->post('/api/engine/workers/start', [EngineController::class, 'startWorkers'], ['auth', 'csrf', 'role:operator']);
    $router->post('/api/engine/workers/stop', [EngineController::class, 'stopWorkers'], ['auth', 'csrf', 'role:operator']);
    $router->post('/api/engine/workers/cleanup', [EngineController::class, 'cleanupWorkers'], ['auth', 'csrf', 'role:operator']);
    $router->delete('/api/engine/workers/{name}', [EngineController::class, 'removeWorker'], ['auth', 'csrf', 'role:operator']);
    $router->put('/api/engine/settings', [EngineController::class, 'settings'], ['auth', 'csrf', 'role:operator']);
    $router->post('/api/engine/tick', [EngineController::class, 'tick'], ['auth', 'csrf', 'role:operator']);
    $router->get('/api/events', [EngineController::class, 'events'], ['auth', 'role:operator']);

    // Avvisi (0.6)
    $router->get('/api/notifications', [NotificationController::class, 'index'], ['auth', 'role:operator']);
    $router->post('/api/notifications/read', [NotificationController::class, 'read'], ['auth', 'csrf', 'role:operator']);
    $router->get('/api/notifications/settings', [NotificationController::class, 'settings'], ['auth', 'role:operator']);
    $router->put('/api/notifications/settings', [NotificationController::class, 'saveSettings'], ['auth', 'csrf', 'role:admin']);
    $router->post('/api/notifications/test-pc', [NotificationController::class, 'testPc'], ['auth', 'csrf', 'role:admin']);

    // Esportazioni (link diretti, GET)
    $router->get('/api/export/events', [ExportController::class, 'events'], ['auth', 'role:operator']);
    $router->get('/api/export/messages', [ExportController::class, 'messages'], ['auth', 'role:operator']);
    $router->get('/api/export/ai-requests', [ExportController::class, 'aiRequests'], ['auth', 'role:operator']);
    $router->get('/api/export/memory', [ExportController::class, 'memory'], ['auth', 'role:operator']);
    $router->get('/api/export/project/{id}', [ExportController::class, 'project'], ['auth', 'role:operator']);
    $router->get('/api/export/task/{id}', [ExportController::class, 'task'], ['auth', 'role:operator']);
    $router->get('/api/export/logs', [ExportController::class, 'logs'], ['auth', 'role:admin']);
    $router->get('/api/export/agents', [ExportController::class, 'agents'], ['auth', 'role:admin']);

    // Workspace (Fase 5): file reali per progetto, versioni, diff, ripristino
    $router->get('/api/ws/projects/{id}/tree', [WorkspaceController::class, 'tree'], ['auth', 'role:operator']);
    $router->get('/api/ws/projects/{id}/search', [WorkspaceController::class, 'search'], ['auth', 'role:operator']);
    $router->get('/api/ws/projects/{id}/operations', [WorkspaceController::class, 'operations'], ['auth', 'role:operator']);
    $router->get('/api/ws/projects/{id}/export', [WorkspaceController::class, 'export'], ['auth', 'role:operator']);
    $router->post('/api/ws/projects/{id}/files', [WorkspaceController::class, 'create'], ['auth', 'csrf', 'role:operator']);
    $router->get('/api/ws/files/{id}', [WorkspaceController::class, 'show'], ['auth', 'role:operator']);
    $router->put('/api/ws/files/{id}', [WorkspaceController::class, 'save'], ['auth', 'csrf', 'role:operator']);
    $router->delete('/api/ws/files/{id}', [WorkspaceController::class, 'delete'], ['auth', 'csrf', 'role:admin']);
    $router->get('/api/ws/files/{id}/history', [WorkspaceController::class, 'history'], ['auth', 'role:operator']);
    $router->get('/api/ws/files/{id}/versions/{no}', [WorkspaceController::class, 'version'], ['auth', 'role:operator']);
    $router->get('/api/ws/files/{id}/diff', [WorkspaceController::class, 'diff'], ['auth', 'role:operator']);
    $router->get('/api/ws/files/{id}/download', [WorkspaceController::class, 'download'], ['auth', 'role:operator']);
    $router->post('/api/ws/files/{id}/restore', [WorkspaceController::class, 'restore'], ['auth', 'csrf', 'role:operator']);
    $router->post('/api/ws/files/{id}/sync', [WorkspaceController::class, 'sync'], ['auth', 'csrf', 'role:operator']);
};