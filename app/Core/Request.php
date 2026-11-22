<?php
declare(strict_types=1);

namespace App\Core;

final class Request
{
    /** @var array<string,mixed> */
    public array $attributes = [];
    private ?array $json = null;

    /**
     * @param array<string,mixed>  $query
     * @param array<string,string> $headers chiavi in minuscolo
     */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query,
        public readonly array $headers,
        public readonly string $rawBody,
        public readonly string $ip,
    ) {
    }

    public static function fromGlobals(): self
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $path = rawurldecode((string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/'));
        [$path, $link] = self::stripBase($path);
        Config::set('app.link_base', $link);

        $headers = [];
        foreach ($_SERVER as $k => $v) {
            if (str_starts_with($k, 'HTTP_')) {
                $headers[strtolower(str_replace('_', '-', substr($k, 5)))] = (string) $v;
            }
        }
        foreach (['CONTENT_TYPE' => 'content-type', 'CONTENT_LENGTH' => 'content-length'] as $sk => $hk) {
            if (isset($_SERVER[$sk])) {
                $headers[$hk] = (string) $_SERVER[$sk];
            }
        }

        $max = (int) Config::get('app.max_body_bytes', 1048576);
        if ((int) ($headers['content-length'] ?? 0) > $max) {
            throw new HttpException(413, 'Corpo della richiesta troppo grande.', 'PAYLOAD_TOO_LARGE');
        }
        $body = (string) file_get_contents('php://input', false, null, 0, $max + 1);
        if (strlen($body) > $max) {
            throw new HttpException(413, 'Corpo della richiesta troppo grande.', 'PAYLOAD_TOO_LARGE');
        }

        return new self($method, $path, $_GET, $headers, $body, (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0'));
    }

    /**
     * Rimuove dal path la sottocartella in cui l'app e' installata (es. /ai-software-house
     * in htdocs di XAMPP, con o senza /public). Restituisce [path, prefisso per i link].
     *
     * @return array{0:string,1:string}
     */
    public static function stripBase(string $path): array
    {
        $link = (string) Config::get('app.base_path', '');
        $candidates = [];
        if ($link !== '') {
            $candidates[] = $link;
        } else {
            $dir = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php'))), '/');
            if ($dir === '.') {
                $dir = '';
            }
            $candidates[] = $dir;
            if (str_ends_with($dir, '/public')) {
                $link = substr($dir, 0, -7);
                $candidates[] = $link;
            } else {
                $link = $dir;
            }
        }
        usort($candidates, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
        foreach ($candidates as $b) {
            if ($b !== '' && ($path === $b || str_starts_with($path, $b . '/'))) {
                $path = substr($path, strlen($b)) ?: '/';
                break;
            }
        }
        return [$path, $link];
    }

    public function header(string $name, ?string $default = null): ?string
    {
        return $this->headers[strtolower($name)] ?? $default;
    }

    /** @return array<string,mixed> */
    public function json(): array
    {
        if ($this->json !== null) {
            return $this->json;
        }
        if (trim($this->rawBody) === '') {
            return $this->json = [];
        }
        $data = json_decode($this->rawBody, true);
        if (!is_array($data) || json_last_error() !== JSON_ERROR_NONE) {
            throw new HttpException(400, 'JSON non valido.', 'INVALID_JSON');
        }
        return $this->json = $data;
    }
}
