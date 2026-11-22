<?php
declare(strict_types=1);

namespace App\Core;

class HttpException extends \RuntimeException
{
    /**
     * @param array<string,string> $headers
     * @param array<string,mixed>  $details
     */
    public function __construct(
        public readonly int $status,
        string $message,
        public readonly string $errorCode = 'ERROR',
        public readonly string $category = 'VALIDATION_ERROR',
        public readonly array $headers = [],
        public readonly array $details = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }
}
