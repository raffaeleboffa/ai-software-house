<?php
declare(strict_types=1);

// Runner minimale senza dipendenze: php tests/run.php
// Copre solo logica pura (nessun DB). I test di integrazione arrivano con PHPUnit.
require dirname(__DIR__) . '/app/bootstrap.php';

use App\Core\Env;
use App\Core\Router;
use App\Core\SqlSplitter;

$passed = 0;
$failed = 0;
function check(string $name, bool $cond): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        echo "  ok   {$name}\n";
    } else {
        $failed++;
        echo "  FAIL {$name}\n";
    }
}

echo "Env\n";
$e = Env::parse("A=1\n# commento\nB=\"x y\"\nC='lit # no'\nD=val # inline\n\nbad line\n");
check('valore semplice', $e['A'] === '1');
check('virgolette doppie', $e['B'] === 'x y');
check('virgolette singole', $e['C'] === 'lit # no');
check('commento inline', $e['D'] === 'val');
check('riga invalida ignorata', !isset($e['bad line']));

echo "SqlSplitter\n";
$s = SqlSplitter::split("CREATE TABLE a (x VARCHAR(5) DEFAULT 'a;b'); -- c; d\nINSERT INTO a VALUES ('it''s;');\n/* x; */ SELECT 1");
check('3 istruzioni', count($s) === 3);
check('; in stringa preservato', str_contains($s[0], "'a;b'"));
check('apostrofo raddoppiato', str_contains($s[1], "'it''s;'"));

echo "Router\n";
$r = new Router();
$r->get('/api/items/{id}', fn() => null);
$r->post('/api/items', fn() => null);
[$hit, ] = $r->match('GET', '/api/items/42');
check('match con parametro', $hit !== null && $hit['params']['id'] === '42');
[$miss, $allowed] = $r->match('DELETE', '/api/items');
check('405: metodi consentiti', $miss === null && $allowed === ['POST']);
[$none, $allowed2] = $r->match('GET', '/nope');
check('404', $none === null && $allowed2 === []);

echo "Request::stripBase (XAMPP in sottocartella)\n";
use App\Core\Request;
$_SERVER['SCRIPT_NAME'] = '/ai-software-house/public/index.php';
[$p1, $l1] = Request::stripBase('/ai-software-house/api/health');
check('via root .htaccess', $p1 === '/api/health' && $l1 === '/ai-software-house');
[$p2, ] = Request::stripBase('/ai-software-house/public/api/health');
check('accesso diretto a /public', $p2 === '/api/health');
[$p3, ] = Request::stripBase('/ai-software-house/');
check('radice', $p3 === '/');
[$p4, ] = Request::stripBase('/ai-software-house-evil/api');
check('confine di segmento', $p4 === '/ai-software-house-evil/api');
$_SERVER['SCRIPT_NAME'] = '/index.php';
[$p5, $l5] = Request::stripBase('/api/health');
check('server integrato', $p5 === '/api/health' && $l5 === '');

echo "ErrorClassifier / Backoff / Crypto (Fase 2)\n";
use App\Providers\Backoff;
use App\Providers\ErrorClassifier;
use App\Providers\TokenEstimator;
$c = ErrorClassifier::fromHttp(429, '{"error":{"message":"Too many requests"}}', '12');
check('429 = RATE_LIMIT retryable con Retry-After', $c['category'] === 'RATE_LIMIT' && $c['retryable'] && $c['retryAfter'] === 12);
check('401 permanente', !ErrorClassifier::fromHttp(401, '{}')['retryable'] && ErrorClassifier::fromHttp(401, '{}')['code'] === 'AUTH_FAILED');
check('400 con limite token', ErrorClassifier::fromHttp(400, '{"error":{"message":"maximum context length exceeded"}}')['code'] === 'INPUT_TOKEN_LIMIT');
check('400 generico non retryable', !ErrorClassifier::fromHttp(400, 'bad')['retryable']);
foreach ([500, 502, 503] as $h) {
    check("{$h} retryable", ErrorClassifier::fromHttp($h, '')['retryable']);
}
check('timeout cURL', ErrorClassifier::fromCurl(28, 't')['category'] === 'TIMEOUT');
check('SSL non retryable', !ErrorClassifier::fromCurl(60, 'x')['retryable']);
check('Retry-After in secondi', ErrorClassifier::parseRetryAfter('30') === 30 && ErrorClassifier::parseRetryAfter(null) === null);
check('backoff minimo (jitter 0)', Backoff::delay(1, 5, 60, null, 0.0) === 2.5);
check('backoff massimo (jitter 1)', Backoff::delay(1, 5, 60, null, 1.0) === 5.0);
check('backoff esponenziale', Backoff::delay(3, 5, 60, null, 1.0) === 20.0);
check('backoff limitato al massimo', Backoff::delay(10, 5, 60, null, 1.0) === 60.0);
check('Retry-After vince sul backoff', Backoff::delay(1, 5, 60, 45, 0.0) === 45.0);
check('stima token > 0', TokenEstimator::estimateMessages([['role' => 'user', 'content' => str_repeat('a', 320)]]) >= 100);
if (function_exists('openssl_encrypt')) {
    $k = random_bytes(32);
    $enc = \App\Core\Crypto::encrypt('nvapi-segreto', $k);
    check('cifratura round-trip', \App\Core\Crypto::decrypt($enc, $k) === 'nvapi-segreto' && !str_contains($enc, 'segreto'));
    $bad = false;
    try { \App\Core\Crypto::decrypt($enc, random_bytes(32)); } catch (\RuntimeException) { $bad = true; }
    check('chiave errata rifiutata', $bad);
} else {
    echo "  salto  cifratura: estensione openssl assente\n";
}

echo "Memoria, prompt, agenti (Fase 3)\n";
use App\Agents\AgentManager;
use App\Agents\PromptBuilder;
use App\Memory\MemoryRanker;
$kw = MemoryRanker::keywords('Come devo configurare il database MySQL per il progetto?');
check('parole chiave senza stopword', in_array('database', $kw, true) && in_array('mysql', $kw, true) && !in_array('come', $kw, true));
$now = time();
$mk = fn(int $id, string $title, string $content, int $imp = 3, string $tags = '', string $scope = 'company', ?int $sid = null, ?string $upd = null): array => [
    'id' => $id, 'scope' => $scope, 'scope_id' => $sid, 'kind' => 'standard', 'title' => $title, 'content' => $content, 'tags' => $tags,
    'importance' => $imp, 'updated_at' => $upd ?? gmdate('Y-m-d H:i:s', $now),
];
$entries = [
    $mk(1, 'Convenzioni database', 'Usare InnoDB e utf8mb4 per tutte le tabelle MySQL', 3, 'database,mysql'),
    $mk(2, 'Palette colori', 'Usare il verde petrolio come accento', 3, 'ui'),
    $mk(3, 'Regola sempre valida', 'Mai SQL concatenato', 5),
    $mk(4, 'Altro database', 'Nota vecchia sul database', 1, '', 'company', null, gmdate('Y-m-d H:i:s', $now - 400 * 86400)),
];
$ranked = MemoryRanker::rank($entries, 'configura il database mysql', $now);
$ids = array_column($ranked, 'id');
check('la voce pertinente e\' prima', $ids[0] === 3 || $ids[0] === 1);
check('voce non pertinente esclusa', !in_array(2, $ids, true));
check('voce essenziale (imp. 5) sempre inclusa', in_array(3, $ids, true));
check('pertinente batte vecchia e poco importante', array_search(1, $ids, true) < array_search(4, $ids, true));
$none = MemoryRanker::rank($entries, '', $now);
check('senza query solo le essenziali', array_column($none, 'id') === [3]);
$sel = MemoryRanker::select($ranked, 1, 2500);
check('limite top-k', count($sel) === 1);
$tight = MemoryRanker::select($ranked, 10, 60);
check('limite budget caratteri', count($tight) < count($ranked));
$long = [$mk(9, 'Lunga', str_repeat('x', 2000), 5)];
check('estratto troncato', mb_strlen(MemoryRanker::select($long, 5, 5000, 600)[0]['excerpt']) <= 600);
$own = MemoryRanker::score($mk(5, 't', 'database', 3, '', 'agent', 7), ['database'], $now, 7, null)['score'];
$other = MemoryRanker::score($mk(5, 't', 'database', 3, '', 'agent', 8), ['database'], $now, 7, null)['score'];
check('memoria del proprio agente favorita', $own > $other);
$agent = ['name' => 'Backend', 'role_name' => 'Backend Developer AI', 'competencies' => ['PHP', 'PDO'], 'system_prompt' => 'Implementa in PHP.'];
$p = PromptBuilder::build($agent, 'Crea il servizio utenti', [['scope' => 'company', 'kind' => 'standard', 'title' => 'SQL', 'excerpt' => "Solo query\nparametrizzate"]], 'Regole comuni.');
check('prompt: regole comuni + ruolo + memoria', str_contains($p['system'], 'Regole comuni.') && str_contains($p['system'], 'Implementa in PHP.') && str_contains($p['system'], 'Memoria pertinente'));
check('prompt: due messaggi system/user', count($p['messages']) === 2 && $p['messages'][1]['content'] === 'Crea il servizio utenti');
check('prompt: memoria su una riga', str_contains($p['system'], 'Solo query parametrizzate'));
check('prompt senza memoria non ha la sezione', !str_contains(PromptBuilder::build($agent, 'x', [], 'R')['system'], 'Memoria pertinente'));
check('slug', AgentManager::slugify('Project Manager AI') === 'project-manager-ai' && AgentManager::slugify('  Perché? ') === 'perche');
$cfg = require BASE_PATH . '/config/agents.php';
check('13 ruoli predefiniti', count($cfg['roles']) === 13);
$okRoles = true;
foreach ($cfg['roles'] as $slug => $r) {
    foreach ($r['permissions'] as $perm) {
        if (!isset($cfg['permissions'][$perm])) { $okRoles = false; echo "    permesso sconosciuto {$perm} in {$slug}\n"; }
    }
    if (mb_strlen($r['prompt']) < 100 || !in_array($r['purpose'], ['general', 'code', 'reasoning', 'fast'], true)) { $okRoles = false; }
}
check('ruoli: permessi nel catalogo e prompt validi', $okRoles);
check('nessun ruolo ha di default il permesso distruttivo', !array_filter($cfg['roles'], fn($r) => in_array('workspace.delete', $r['permissions'], true)));

echo "DAG, piano del PM, esito revisione, workflow (Fase 4)\n";
use App\TaskEngine\DagValidator;
use App\TaskEngine\PlanException;
use App\TaskEngine\PlanParser;
use App\TaskEngine\ReviewVerdict;
check('DAG valido', DagValidator::cyclicNodes([1, 2, 3], [[2, 1], [3, 2]]) === []);
check('DAG con ciclo', DagValidator::cyclicNodes([1, 2, 3], [[2, 1], [3, 2], [1, 3]]) !== []);
check('auto-dipendenza', DagValidator::cyclicNodes([1], [[1, 1]]) === [1]);
check('arco che chiude un ciclo', DagValidator::wouldCreateCycle([[2, 1], [3, 2]], 1, 3) === true);
check('arco lecito', DagValidator::wouldCreateCycle([[2, 1], [3, 2]], 4, 3) === false);
check('self-edge', DagValidator::wouldCreateCycle([], 5, 5) === true);

$roles = ['business_analyst', 'software_architect', 'backend_developer', 'frontend_developer', 'qa_engineer', 'code_reviewer', 'security_engineer', 'ui_ux_designer', 'project_manager'];
$wfCfg = require BASE_PATH . '/config/workflow.php';
$parse = static fn(string $t): array => PlanParser::parse($t, $roles, $wfCfg['plan_phases'], $wfCfg['required_phases']);
$plan = [
    'summary' => 'Piano di prova per una piattaforma.',
    'skipped_phases' => [],
    'tasks' => [
        ['key' => 'ui', 'title' => 'Design interfaccia', 'description' => 'Progettare le schermate principali.', 'role' => 'ui_ux_designer', 'phase' => 'design', 'depends_on' => []],
        ['key' => 'be', 'title' => 'API backend', 'description' => 'Implementare le API REST richieste.', 'role' => 'backend_developer', 'phase' => 'development', 'depends_on' => ['ui']],
        ['key' => 'rev', 'title' => 'Revisione codice', 'description' => 'Revisionare il codice del backend.', 'role' => 'code_reviewer', 'phase' => 'review', 'depends_on' => ['be']],
        ['key' => 'qa', 'title' => 'Test funzionali', 'description' => 'Verificare i flussi principali.', 'role' => 'qa_engineer', 'phase' => 'testing', 'depends_on' => ['rev']],
        ['key' => 'sec', 'title' => 'Analisi sicurezza', 'description' => 'Verificare autorizzazioni e input.', 'role' => 'security_engineer', 'phase' => 'security', 'depends_on' => ['rev']],
    ],
];
$ok = $parse("Ecco il piano:\n```json\n" . json_encode($plan) . "\n```");
check('piano valido (blocco ```json)', count($ok['tasks']) === 5 && $ok['summary'] !== '');
check('piano valido senza fence', count($parse('Testo prima ' . json_encode($plan) . ' testo dopo')['tasks']) === 5);
$expectError = static function (callable $fn, string $needle): bool {
    try { $fn(); } catch (PlanException $e) { return str_contains(implode(' ', $e->errors), $needle); }
    return false;
};
check('nessun JSON', $expectError(fn() => $parse('solo testo'), 'JSON'));
$bad = $plan; $bad['tasks'][1]['role'] = 'cuoco';
check('ruolo sconosciuto', $expectError(fn() => $parse(json_encode($bad)), 'cuoco'));
$bad = $plan; $bad['tasks'][0]['depends_on'] = ['qa'];
check('dipendenze circolari', $expectError(fn() => $parse(json_encode($bad)), 'circolari'));
$bad = $plan; $bad['tasks'][1]['depends_on'] = ['fantasma'];
check('dipendenza inesistente', $expectError(fn() => $parse(json_encode($bad)), 'fantasma'));
$bad = $plan; array_shift($bad['tasks']); $bad['tasks'][0]['depends_on'] = [];
check('fase richiesta mancante senza motivo', $expectError(fn() => $parse(json_encode($bad)), 'design'));
$bad['skipped_phases'] = [['phase' => 'design', 'reason' => 'Progetto senza interfaccia: solo API.']];
check('fase saltata con motivazione accettata', count($parse(json_encode($bad))['skipped']) === 1);
$bad['skipped_phases'] = [['phase' => 'design', 'reason' => 'no']];
check('motivazione troppo breve rifiutata', $expectError(fn() => $parse(json_encode($bad)), 'motivazione'));
$bad = $plan; $bad['tasks'][2]['depends_on'] = [];
check('revisione senza dipendenze rifiutata', $expectError(fn() => $parse(json_encode($bad)), 'revisione'));
$bad = $plan; $bad['tasks'][1]['key'] = 'ui';
check('key duplicata', $expectError(fn() => $parse(json_encode($bad)), 'duplicata'));

check('esito: approvato', ReviewVerdict::parse("ESITO: APPROVATO\nTutto ok.") === 'APPROVED');
check('esito: modifiche', ReviewVerdict::parse("**ESITO: MODIFICHE RICHIESTE**\n- bloccante") === 'CHANGES');
check('esito: assente', ReviewVerdict::parse('Sembra tutto a posto.') === null);
check('esito: ignorato se tardivo', ReviewVerdict::parse(str_repeat('x', 400) . ' ESITO: APPROVATO') === null);

$agentsCfg = require BASE_PATH . '/config/agents.php';
$wfOk = true;
foreach ($wfCfg['bootstrap'] as $phase => $def) {
    if (!isset($agentsCfg['roles'][$def['role']]) || !isset($wfCfg['phases'][$phase])) { $wfOk = false; }
}
check('workflow: task iniziali su ruoli e fasi esistenti', $wfOk && isset($agentsCfg['roles'][$wfCfg['delivery_task']['role']]));
check('workflow: 12 fasi', count($wfCfg['phases']) === 12);
check('workflow: fasi del piano e richieste sono fasi note', !array_diff(array_merge($wfCfg['plan_phases'], $wfCfg['required_phases']), array_keys($wfCfg['phases'])));

echo "Stato installazione e configurazione AI (Fase 4b)\n";
use App\Services\SetupService;
check('db sconosciuto = da installare', SetupService::classify(1049, true) === 'not_installed');
check('tabella assente = da installare', SetupService::classify(1146, true) === 'not_installed');
check('connessione rifiutata = non raggiungibile', SetupService::classify(2002, false) === 'unreachable');
check('accesso negato con .env = non raggiungibile (non reinstallare)', SetupService::classify(1045, true) === 'unreachable');
check('accesso negato senza .env = da installare', SetupService::classify(1045, false) === 'not_installed');
$ai = require BASE_PATH . '/config/ai.php';
check('config AI: streaming e tetto di durata', is_bool($ai['stream']) && $ai['max_total_seconds'] >= 300 && $ai['timeout_retry_max'] >= 0);
$msg = ErrorClassifier::fromCurl(28, 'Operation timed out')['message'];
check('messaggio di timeout con suggerimenti', str_contains($msg, 'Output massimo') && str_contains($msg, 'timeout'));

echo "Regressioni 0.6 (ciclo di revisione, avvisi, numerazione)\n";
use App\Notifications\NotificationManager;
// Scenario del bug segnalato: R = revisione, F = correzione (dipende da R), NR = nuova revisione (dipende da F), Q = QA (dipende da R).
$R = 1; $F = 2; $NR = 3; $Q = 4;
$edges = [[$F, $R], [$NR, $F], [$Q, $R]];
check('BUG: collegare la correzione alla nuova revisione crea un ciclo', DagValidator::wouldCreateCycle($edges, $F, $NR) === true);
check('collegare il QA in attesa alla nuova revisione e\' lecito', DagValidator::wouldCreateCycle($edges, $Q, $NR) === false);
check('approvazione del piano = avviso da leggere', NotificationManager::mapEvent('PLAN_READY')[1] === 'attention');
check('task fallito = problema', NotificationManager::mapEvent('TASK_FAILED')[1] === 'problem');
check('task bloccato = problema', NotificationManager::mapEvent('TASK_BLOCKED')[1] === 'problem');
check('completamento = solo informativo', NotificationManager::mapEvent('PROJECT_COMPLETED')[1] === 'info');
check('eventi ordinari non generano avvisi', NotificationManager::mapEvent('TASK_STARTED') === null && NotificationManager::mapEvent('TASK_COMPLETED') === null);
check('impostazioni avvisi: valori predefiniti', NotificationManager::defaults()['sound'] === true && NotificationManager::defaults()['repeat_minutes'] === 3);
check('contesto per fase: le revisioni vedono piu\' codice', $wfCfg['context_by_phase']['review'][0] > $wfCfg['dependency_excerpt_chars'] * 3);
check('contesto per fase: totale >= singolo task', !array_filter($wfCfg['context_by_phase'], fn($c) => $c[1] < $c[0]));

echo "Continuazioni, worker, avvisi (0.7)\n";
use App\TaskEngine\TaskExecutor;
$prev = 'una frase molto lunga che si interrompe qui nel mezzo di un tes';
check('continuazione: elimina la ripetizione iniziale', TaskExecutor::joinContinuation($prev, 'nel mezzo di un testo che continua') === 'una frase molto lunga che si interrompe qui nel mezzo di un testo che continua');
check('continuazione: senza sovrapposizione concatena', TaskExecutor::joinContinuation('ciao ', 'mondo') === 'ciao mondo');
check('continuazione: parola spezzata', TaskExecutor::joinContinuation('hello wor', 'ld') === 'hello world');
check('config: soglia worker morto < lease task orfano', $wfCfg['worker_dead_after_seconds'] < $wfCfg['task_orphan_after_seconds']);
check('config: continuazioni e tetto riavvii', $wfCfg['max_continuations'] >= 1 && $wfCfg['max_restarts_per_hour'] >= 1);
check('avviso per riavvio worker sospeso = problema', NotificationManager::mapEvent('WORKER_RESTART_LIMIT')[1] === 'problem');
$revRoles = ['code_reviewer', 'qa_engineer', 'security_engineer'];
$okTok = true;
foreach ($revRoles as $slug) { if ($agentsCfg['roles'][$slug]['max_output'] < 6144) { $okTok = false; } }
check('revisori/QA/sicurezza: output predefinito >= 6144', $okTok);
check('PM: output predefinito >= 4096', $agentsCfg['roles']['project_manager']['max_output'] >= 4096);

echo "Workspace, esportazioni, protocollo file (0.8)\n";
use App\Core\Csv;
use App\Workspace\FileOpParser;
use App\Workspace\FileValidator;
use App\Workspace\LineDiff;
use App\Workspace\PathGuard;
$rejects = static function (string $p): bool { try { PathGuard::normalize($p); } catch (\InvalidArgumentException) { return true; } return false; };
check('percorso valido', PathGuard::normalize('app/Services/User.php') === 'app/Services/User.php');
check('backslash normalizzati', PathGuard::normalize('app\\Services\\User.php') === 'app/Services/User.php');
check('.. rifiutato', $rejects('../fuori.php') && $rejects('app/../../x.php'));
check('percorso assoluto rifiutato', $rejects('/etc/passwd.php') && $rejects('C:/Windows/x.php'));
check('file nascosti rifiutati (.htaccess)', $rejects('.htaccess') && $rejects('dir/.user.ini'));
check('.gitignore e README ammessi', PathGuard::normalize('.gitignore') === '.gitignore' && PathGuard::normalize('README') === 'README');
check('spazi e caratteri strani rifiutati', $rejects('a b.php') && $rejects('a;b.php') && $rejects("a\0b.php"));
check('estensioni non ammesse rifiutate', $rejects('tool.exe') && $rejects('run.bat') && $rejects('noext'));
check('nomi riservati di Windows rifiutati', $rejects('con.php') && $rejects('src/nul.js'));
check('profondita\' massima', $rejects(str_repeat('d/', 13) . 'x.php'));

$d = LineDiff::diff("a\nb\nc\n", "a\nx\nc\n");
check('diff: una riga cambiata', $d !== null && $d['added'] === 1 && $d['removed'] === 1);
$same = LineDiff::diff("a\nb\n", "a\nb\n");
check('diff: nessuna differenza', $same !== null && $same['added'] === 0 && $same['removed'] === 0);
$ins = LineDiff::diff("a\nc\n", "a\nb\nc\n");
check('diff: inserimento', $ins['added'] === 1 && $ins['removed'] === 0);
check('diff: troppo grande = null', LineDiff::diff("1\n2\n3\n4\n", "a\nb\nc\nd\n", 2) === null);

$p = FileOpParser::parse("Ecco il lavoro.\n@@@ FILE app/A.php\n<?php\necho 1;\n@@@ END\nFatto.");
check('parser: blocco FILE', count($p['ops']) === 1 && $p['ops'][0]['op'] === 'write' && $p['ops'][0]['path'] === 'app/A.php' && $p['ops'][0]['content'] === "<?php\necho 1;\n");
check('parser: il testo fuori dai blocchi resta, il codice no', str_contains($p['stripped'], 'Ecco il lavoro.') && str_contains($p['stripped'], '[file scritto: app/A.php]') && !str_contains($p['stripped'], 'echo 1'));
$u = FileOpParser::parse("@@@ FILE app/B.php\n<?php\necho 2;");
check('parser: blocco non chiuso (risposta troncata) = nessuna operazione', $u['ops'] === [] && $u['incomplete'] === true && $u['errors'] !== []);
$uc = FileOpParser::parse("@@@ FILE app/B.php\n<?php\necho 2;", true);
check('parser: blocco non chiuso ma risposta completa = chiuso automaticamente', $uc['ops'] !== [] && $uc['ops'][0]['content'] === "<?php\necho 2;" && $uc['incomplete'] === false && $uc['notes'] !== []);
check('parser: chiusura automatica non inventa contenuto oltre quanto scritto', $uc['ops'][0]['content'] === "<?php\necho 2;" && !str_contains($uc['ops'][0]['content'], 'END'));
$pt = FileOpParser::parse("@@@ PATCH app/A.php\n@@@ FIND\necho 1;\n@@@ REPLACE\necho 3;\n@@@ END");
check('parser: PATCH con FIND/REPLACE', $pt['ops'][0]['op'] === 'patch' && $pt['ops'][0]['edits'][0]['find'] === 'echo 1;' && $pt['ops'][0]['edits'][0]['replace'] === 'echo 3;');
$pb = FileOpParser::parse("@@@ PATCH app/A.php\nsolo testo\n@@@ END");
check('parser: PATCH malformata rifiutata', $pb['ops'] === [] && $pb['errors'] !== []);
$rd = FileOpParser::parse("@@@ READ app/A.php\n@@@ LIST .\n@@@ SEARCH Foo bar\n@@@ DELETE old.php");
check('parser: letture e cancellazione', count($rd['reads']) === 3 && $rd['reads'][2]['arg'] === 'Foo bar' && $rd['ops'][0]['op'] === 'delete');
$fe = FileOpParser::parse("@@@ FILE x.js\n```js\nlet a = 1;\n```\n@@@ END");
check('parser: toglie il recinto ``` attorno al codice', $fe['ops'][0]['content'] === "let a = 1;\n");
$md = FileOpParser::parse("@@@ FILE README.md\n```php\necho 1;\n```\n@@@ END");
check('parser: nei file .md i recinti restano', str_contains($md['ops'][0]['content'], '```'));

check('validatore: PHP corretto', FileValidator::check('a.php', "<?php\nfunction f(): int { return 1; }\n") === []);
check('validatore: PHP con errore di sintassi', FileValidator::check('a.php', "<?php\nfunction {\n") !== []);
check('validatore: JSON valido e non valido', FileValidator::check('a.json', '{"a":1}') === [] && FileValidator::check('a.json', '{a:1}') !== []);
check('validatore: segnaposto di omissione', FileValidator::check('a.js', "function a() {\n  // ... resto del codice\n}\n") !== []);
check('validatore: l\'utente puo\' salvare anche con segnaposto', FileValidator::check('a.js', "// ... resto del codice\n", false) === []);
check('validatore: file troppo grande', FileValidator::check('a.txt', str_repeat('x', FileValidator::MAX_FILE_BYTES + 1)) !== []);

$csv = Csv::encode(['a', 'b'], [['=cmd', 'x;y'], ['-5', "riga\nnuova"], [null, true]]);
check('csv: BOM e separatore', str_starts_with($csv, "\xEF\xBB\xBFa;b\r\n"));
check('csv: formule neutralizzate', str_contains($csv, "'=cmd") && !str_contains($csv, ";=cmd"));
check('csv: numeri negativi intatti', str_contains($csv, '-5;'));
check('csv: separatore e a capo tra virgolette', str_contains($csv, '"x;y"') && str_contains($csv, "\"riga\nnuova\""));
check('config: giri di lettura e contesti per fase', $wfCfg['max_tool_rounds'] >= 1 && isset($wfCfg['context_by_phase']['development']));

echo "Rilevamento di letture ripetute dall'agente (0.9.2)\n";
check('firma: stessa lettura = stessa firma', TaskExecutor::readsSignature([['op' => 'list', 'arg' => '.']]) === TaskExecutor::readsSignature([['op' => 'LIST', 'arg' => '.']]));
check('firma: ordine diverso = stessa firma', TaskExecutor::readsSignature([['op' => 'read', 'arg' => 'a.php'], ['op' => 'list', 'arg' => '.']]) === TaskExecutor::readsSignature([['op' => 'list', 'arg' => '.'], ['op' => 'read', 'arg' => 'a.php']]));
check('firma: letture diverse = firme diverse', TaskExecutor::readsSignature([['op' => 'list', 'arg' => '.']]) !== TaskExecutor::readsSignature([['op' => 'list', 'arg' => 'src']]));
check('firma: nessuna lettura = null', TaskExecutor::readsSignature([]) === null);

echo "Regressioni 0.8.1 (revisioni, file, parser)\n";
$rev = "ESITO: MODIFICHE RICHIESTE\n\n### Rilievi bloccanti\n1. **index.html:102** - aria-hidden contraddice role=dialog.\n2. **style.css:3** - contrasto.\n\n### Rilievi importanti\n3. preconnect\n\n### Punti aperti\n- niente";
check('revisione: conta i rilievi bloccanti', ReviewVerdict::blockingCount($rev) === 2);
check('revisione: la sezione bloccanti non include le altre', !str_contains((string) ReviewVerdict::blockingSection($rev), 'preconnect'));
check('revisione: "Nessuno." = zero bloccanti', ReviewVerdict::blockingCount("ESITO: MODIFICHE RICHIESTE\n### Rilievi bloccanti\nNessuno.\n### Rilievi importanti\n1. x") === 0);
check('revisione: sezione assente = sconosciuto (null)', ReviewVerdict::blockingCount("ESITO: MODIFICHE RICHIESTE\n1. qualcosa") === null);
check('revisione: titolo in grassetto', ReviewVerdict::blockingCount("ESITO: MODIFICHE RICHIESTE\n**Rilievi bloccanti**\n- uno\n- due\n**Rilievi importanti**\n- tre") === 2);
$stray = FileOpParser::parse("@@@ END\n@@@ END");
check('parser: @@@ END orfani ignorati', $stray['ops'] === [] && $stray['stripped'] === '');
check('continuazione: la nuova riga con comando va a capo', TaskExecutor::joinContinuation('codice', "@@@ END") === "codice\n@@@ END");
check('config: cicli di revisione 3', $wfCfg['max_review_rounds'] === 3 && str_contains($wfCfg['review_format'], 'bloccant'));

echo "Parser tollerante del piano e richieste di modifica (0.9)\n";
use App\TaskEngine\JsonRepair;
$j = json_encode($plan);
$t1 = $parse((string) preg_replace('/"depends_on":\[\]\}/', '"depends_on":[],}', $j, 1));
check('piano: virgola finale riparata', count($t1['tasks']) === 5 && in_array('virgole finali rimosse', $t1['repairs'], true));
$t2 = $parse(str_replace('"summary"', "// nota del modello\n\"summary\"", $j));
check('piano: commenti nel JSON riparati', count($t2['tasks']) === 5 && in_array('commenti rimossi', $t2['repairs'], true));
$t3 = $parse(str_replace('Progettare le schermate principali.', "Progettare le\nschermate principali.", $j));
check('piano: a capo dentro una stringa riparato', count($t3['tasks']) === 5);
$t4 = $parse(str_replace('Implementare le API REST richieste.', 'Implementare le "API" REST richieste.', $j));
check('piano: virgolette interne non escapate riparate', count($t4['tasks']) === 5 && str_contains($t4['tasks'][1]['description'], '"API"'));
$t5 = $parse(str_replace('"phase":"design","depends_on"', '"phase":"design" "depends_on"', $j));
check('piano: virgola mancante tra proprieta\' riparata', count($t5['tasks']) === 5);
$t6 = $parse(str_replace('"key":"ui"', '"needs_approval":False,"key":"ui"', $j));
check('piano: False/True/None di Python riparati', count($t6['tasks']) === 5);
check('piano: testo con parentesi graffe dopo il JSON ignorato', count($parse($j . "\nNota {importante} finale")['tasks']) === 5);
check('piano: testo con parentesi graffe prima del JSON ignorato', count($parse("Ecco {il piano}:\n" . $j)['tasks']) === 5);
check('piano: JSON troncato segnalato, non "completato" in silenzio', $expectError(fn() => $parse(substr($j, 0, -40)), 'TRONCATA'));
check('piano: l\'errore mostra inizio e fine del JSON', $expectError(fn() => $parse('{"summary": "x", "tasks": [oops'), 'Inizio'));
$ok = JsonRepair::repair('{"a":[1,2,{"b":"c"}]}');
check('riparatore: un JSON valido resta identico', $ok['json'] === '{"a":[1,2,{"b":"c"}]}' && $ok['repairs'] === [] && $ok['truncated'] === false);
$chg = json_encode(['summary' => 'Correggere il bug di collisione.', 'tasks' => [
    ['key' => 'c1', 'title' => 'Correzione collisioni', 'description' => 'Correggere la collisione con il bordo.', 'role' => 'backend_developer', 'phase' => 'fixes', 'depends_on' => ['#7']],
    ['key' => 'c2', 'title' => 'Revisione della correzione', 'description' => 'Verificare la correzione.', 'role' => 'code_reviewer', 'phase' => 'review', 'depends_on' => ['c1']],
]]);
$pc = PlanParser::parse($chg, $roles, $wfCfg['plan_phases'], [], 20, [7, 8]);
check('modifica: riferimento a un task esistente (#7)', $pc['tasks'][0]['depends_existing'] === [7] && $pc['tasks'][0]['depends_on'] === [] && $pc['tasks'][1]['depends_on'] === ['c1']);
check('modifica: riferimento a un task inesistente rifiutato', $expectError(fn() => PlanParser::parse($chg, $roles, $wfCfg['plan_phases'], [], 20, [8]), 'non esiste'));
check('piano iniziale: i riferimenti #N non sono ammessi', $expectError(fn() => $parse($chg), 'piano iniziale'));
check('modifica: nessuna fase obbligatoria', count($pc['tasks']) === 2);
check('config: formato delle modifiche e piano compatto', str_contains($wfCfg['change_format'], '#12') && str_contains($wfCfg['plan_format'], 'COMPATTO'));
check('avviso: proposta del PM', NotificationManager::mapEvent('PROPOSAL_READY')[1] === 'attention');

echo "\n{$passed} ok, {$failed} falliti\n";
exit($failed === 0 ? 0 : 1);
