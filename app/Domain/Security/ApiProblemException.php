<?php

declare(strict_types=1);

namespace App\Domain\Security;

use RuntimeException;

class ApiProblemException extends RuntimeException
{
    /**
     * @param  array<string, mixed>|null  $details
     */
    public function __construct(
        public readonly int $httpStatus,
        public readonly string $errorCode,
        string $message,
        public readonly ?array $details = null,
    ) {
        parent::__construct($message, $httpStatus);
    }
}
