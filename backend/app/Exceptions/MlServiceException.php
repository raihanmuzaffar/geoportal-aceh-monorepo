<?php

namespace App\Exceptions;

use RuntimeException;
use Throwable;

class MlServiceException extends RuntimeException
{
    public function __construct(
        public readonly string $category,
        public readonly bool $retryable,
        int $httpStatus,
        string $message,
        public readonly ?string $transportStage = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $httpStatus, $previous);
    }

    public function apiCode(): string
    {
        return match ($this->category) {
            'REQUEST_TIMEOUT', 'UPSTREAM_TIMEOUT' => 'ML_TIMEOUT',
            'INVALID_REQUEST', 'SCHEMA_MISMATCH', 'TARGET_DEPRECATED', 'TARGET_MISMATCH', 'SECTOR_MISMATCH' => 'VALIDATION_ERROR',
            'INVALID_DATASET' => 'DATASET_INVALID',
            'INTERNAL_ERROR', 'AUTHENTICATION_FAILED', 'ARTIFACT_INVALID', 'TRAINING_FAILED', 'EVALUATION_FAILED' => 'ML_SERVICE_ERROR',
            default => $this->category,
        };
    }
}
