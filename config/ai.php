<?php
declare(strict_types=1);

use App\Core\Env;

return [
    // Streaming: il timeout del provider diventa "nessun dato per N secondi" invece di "durata totale".
    'stream' => Env::bool('AI_STREAM', true),
    // Sotto questa soglia di output massimo la richiesta resta non-streaming (es. prova di connessione).
    'stream_min_output_tokens' => 256,
    // Tetto assoluto di durata di una richiesta in streaming.
    'max_total_seconds' => Env::int('AI_MAX_TOTAL_SECONDS', 1200),
    // Ritentare piu' volte la stessa richiesta pesante dopo un timeout raramente serve.
    'timeout_retry_max' => 1,
];
