<?php

declare(strict_types=1);

namespace App\Exceptions\Apollo;

use RuntimeException;

/**
 * Any non-2xx answer from Apollo (or a malformed payload). Thrown inside the
 * queued lead job so the attempt is retried and, if it never succeeds, the
 * failure lands in the failed_jobs table with the response body attached.
 */
final class ApolloException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $httpStatus = 0,
        public readonly string $responseBody = '',
    ) {
        parent::__construct($message);
    }
}
