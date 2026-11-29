<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Core\Config;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Services\SetupService;

/** Pagine HTML. I dati arrivano dalle API: queste sono solo gusci che JavaScript riempie. */
final class PageController
{
    private function base(): string
    {
        return (string) Config::get('app.link_base', '');
    }

    /** Accesso (login). Se il database e' spento mostra una pagina di aiuto invece dell'installazione. */
    public function home(Request $request, array $params): Response
    {
        $st = (new SetupService())->state();
        return match ($st['state']) {
            'installed' => Response::html(View::page('home', ['title' => 'Accesso', 'script' => 'home.js'])),
            'unreachable' => Response::html(View::page('unreachable', ['title' => 'Database non raggiungibile', 'script' => '', 'detail' => (string) $st['error']]), 503),
            default => Response::redirect($this->base() . '/setup'),
        };
    }

    public function setup(Request $request, array $params): Response
    {
        if ((new SetupService())->isInstalled()) {
            return Response::redirect($this->base() . '/');
        }
        return Response::html(View::page('setup', ['title' => 'Installazione', 'script' => 'setup.js']));
    }

    public function dashboard(Request $request, array $params): Response
    {
        return $this->shell('dashboard', 'Panoramica');
    }

    public function projects(Request $request, array $params): Response
    {
        return $this->shell('projects', 'Progetti', 'projects', 'engine.js');
    }

    public function project(Request $request, array $params): Response
    {
        return $this->shell('project', 'Progetto', 'projects', 'engine.js');
    }

    public function workspace(Request $request, array $params): Response
    {
        return $this->shell('workspace', 'Workspace');
    }

    public function agents(Request $request, array $params): Response
    {
        return $this->shell('agents', 'Agenti');
    }

    public function memory(Request $request, array $params): Response
    {
        return $this->shell('memory', 'Memoria');
    }

    public function activity(Request $request, array $params): Response
    {
        return $this->shell('activity', 'Attività');
    }

    public function providers(Request $request, array $params): Response
    {
        return $this->shell('providers', 'Provider AI');
    }

    public function settings(Request $request, array $params): Response
    {
        return $this->shell('settings', 'Impostazioni');
    }

    /** Errori comuni e soluzioni, cosa manca nelle fasi successive, consigli per progetti migliori. */
    public function help(Request $request, array $params): Response
    {
        return $this->shell('help', 'Guida');
    }

    private function shell(string $name, string $title, ?string $nav = null, ?string $extra = null): Response
    {
        if (!(new SetupService())->isInstalled()) {
            return Response::redirect($this->base() . '/'); // la home decide: installazione o database spento
        }
        return Response::html(View::page($name, ['title' => $title, 'script' => $name . '.js', 'shell' => true, 'nav' => $nav ?? $name, 'extra' => $extra]));
    }
}