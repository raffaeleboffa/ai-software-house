<?php
declare(strict_types=1);

namespace App\Providers;

/** Esito normalizzato di una chiamata a un provider AI. */
final class ProviderResult
{
    public function __construct(
        public readonly bool $ok,
        public readonly int $httpStatus = 0,
        public readonly string $text = '',
        public readonly ?string $finishReason = null,
        /** COMPLETED | OUTPUT_LIMIT_REACHED | TIMEOUT | CONNECTION_INTERRUPTED | PROVIDER_ERROR | INVALID_OUTPUT | PARTIALLY_RECEIVED */
        public readonly string $completionStatus = 'COMPLETED',
        public readonly int $inputTokens = 0,
        public readonly int $outputTokens = 0,
        public readonly ?string $errorCategory = null,
        public readonly ?string $errorCode = null,
        public readonly ?string $errorMessage = null,
        public readonly bool $retryable = false,
        public readonly ?int $retryAfter = null,
        public readonly int $durationMs = 0,
    ) {
    }

    public function withDuration(int $ms): self
    {
        return new self(
            $this->ok, $this->httpStatus, $this->text, $this->finishReason, $this->completionStatus,
            $this->inputTokens, $this->outputTokens, $this->errorCategory, $this->errorCode,
            $this->errorMessage, $this->retryable, $this->retryAfter, $ms
        );
    }
}
