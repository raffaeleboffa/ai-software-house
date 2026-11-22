# Provider AI

Provider iniziale: **NVIDIA NIM**, API compatibile OpenAI. Base URL `https://integrate.api.nvidia.com/v1`, `POST /chat/completions`, `GET /models`, header `Authorization: Bearer nvapi-...`.

## Aggiungerne un altro
Il driver e' `openai_compatible` (`app/Providers/OpenAiCompatibleClient.php`): basta una riga in `api_providers` con un altro `base_url`. Provider con formato diverso richiedono un nuovo client con lo stesso contratto (`chat()` -> `ProviderResult`) e la selezione per `driver` in `AiProviderManager`.

## API key
Cifrate con OpenSSL (AES-256-GCM, attivo di default in XAMPP) usando `APP_KEY` in `.env` (generata al primo salvataggio). Non tornano mai al browser. **Se perdi `.env` le chiavi salvate non sono recuperabili**: vanno reinserite.

## Modelli
Gli ID non sono scritti nel codice: "Scarica elenco modelli" legge `GET /models`, poi scegli quali attivare e imposti contesto e output massimo (il provider non li fornisce). Con questi valori le richieste troppo grandi vengono rifiutate prima dell'invio.

## Certificati SSL su XAMPP/Windows
Se compare un errore SSL: imposta `curl.cainfo` in `php.ini` (es. `C:\xampp\apache\bin\curl-ca-bundle.crt`) oppure `AI_CA_BUNDLE=percorso` in `.env`. Il client prova da solo i percorsi tipici di XAMPP. La verifica SSL non viene mai disattivata.

## Aggiornamento database
Dopo aver sostituito i file, apri la home: se ci sono migrazioni in attesa compare "Applica aggiornamenti al database" (solo admin).
