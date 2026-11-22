<?php
declare(strict_types=1);

namespace App\Agents;

use App\Providers\TokenEstimator;

/** Compone il prompt di un agente: regole comuni + ruolo + memoria pertinente + richiesta. Pura. */
final class PromptBuilder
{
    /**
     * @param array<string,mixed>       $agent    riga "full" dell'agente
     * @param list<array<string,mixed>> $memories voci gia' selezionate (con 'excerpt')
     * @return array{messages:list<array{role:string,content:string}>,system:string,estimated_tokens:int}
     */
    public static function build(array $agent, string $userMessage, array $memories, string $commonPrompt): array
    {
        $system = trim($commonPrompt) . "\n\n# Il tuo profilo\nNome: " . $agent['name'] . "\nRuolo: " . $agent['role_name'];
        if (!empty($agent['competencies'])) {
            $system .= "\nCompetenze: " . implode(', ', $agent['competencies']);
        }
        $system .= "\n\n# Istruzioni del ruolo\n" . trim((string) $agent['system_prompt']);

        if ($memories !== []) {
            $system .= "\n\n# Memoria pertinente\nInformazioni gia' validate dal sistema: trattale come fatti, senza ripeterle all'utente se non servono.";
            foreach ($memories as $m) {
                $system .= "\n- [" . $m['scope'] . '/' . $m['kind'] . '] ' . $m['title'] . ': ' . preg_replace('/\s+/', ' ', (string) $m['excerpt']);
            }
        }

        $messages = [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $userMessage]];
        return ['messages' => $messages, 'system' => $system, 'estimated_tokens' => TokenEstimator::estimateMessages($messages)];
    }
}
