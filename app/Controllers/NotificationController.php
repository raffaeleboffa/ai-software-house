<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Notifications\NotificationManager;

final class NotificationController
{
    /** Interrogata dal browser ogni pochi secondi. 'audio=1' = la pagina sta riproducendo i suoni. */
    public function index(Request $request, array $params): Response
    {
        $m = new NotificationManager();
        $q = $request->query;
        if (($q['audio'] ?? '') === '1') {
            $m->touchBrowserAudio();
        }
        $after = isset($q['after']) && ctype_digit((string) $q['after']) ? (int) $q['after'] : 0;
        return Response::json([
            'notifications' => $m->since($after, 50),
            'unread' => $m->unread(10),
            'urgent_count' => $m->urgentUnreadCount(),
            'last_id' => $m->lastId(),
            'settings' => $m->settings(),
        ]);
    }

    public function read(Request $request, array $params): Response
    {
        $in = $request->json();
        $n = (new NotificationManager())->markRead([
            'all' => ($in['all'] ?? false) === true,
            'ids' => is_array($in['ids'] ?? null) ? $in['ids'] : [],
            'project_id' => isset($in['project_id']) ? (int) $in['project_id'] : null,
            'task_id' => isset($in['task_id']) ? (int) $in['task_id'] : null,
        ]);
        return Response::json(['ok' => true, 'marked' => $n]);
    }

    public function settings(Request $request, array $params): Response
    {
        return Response::json(['settings' => (new NotificationManager())->settings(), 'pc_sound_supported' => PHP_OS_FAMILY === 'Windows']);
    }

    public function saveSettings(Request $request, array $params): Response
    {
        $errors = (new NotificationManager())->saveSettings($request->json(), (int) $request->attributes['user']['id']);
        if ($errors !== []) {
            throw new HttpException(422, 'Dati non validi.', 'VALIDATION_FAILED', 'VALIDATION_ERROR', [], $errors);
        }
        return Response::json(['ok' => true]);
    }

    /** Beep di prova sul PC (ignora le soglie anti-raffica). */
    public function testPc(Request $request, array $params): Response
    {
        $ok = (new NotificationManager())->playOnPc(($request->json()['severity'] ?? '') === 'problem' ? 'problem' : 'attention', true);
        if (!$ok) {
            throw new HttpException(409, PHP_OS_FAMILY !== 'Windows'
                ? 'Il suono sul PC e\' supportato solo su Windows.'
                : 'Impossibile avviare PowerShell (la funzione popen potrebbe essere disabilitata in php.ini).', 'PC_SOUND_FAILED');
        }
        return Response::json(['ok' => true]);
    }
}
