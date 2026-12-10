<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Meta refused a Cloud API call. Carries Meta's numeric error code (131008,
 * 131026, …) as well as its message, because the code is what decides
 * what happens next and what the OTP log records.
 *
 * A RuntimeException, as before, so nothing that already catches those
 * changes.
 */
class WhatsAppApiException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?int $metaCode = null,
        public readonly ?int $httpStatus = null,
    ) {
        parent::__construct($message);
    }
}
