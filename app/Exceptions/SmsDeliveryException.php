<?php

namespace App\Exceptions;

use RuntimeException;

/** Only local categories and bounded numeric error codes. Never attach a raw provider reply. */
final class SmsDeliveryException extends RuntimeException
{
    public function __construct(
        public readonly string $reason,
        public readonly ?int $httpStatus = null,
        public readonly ?array $diagnostic = null,
    ) {
        parent::__construct('SMS delivery was not confirmed.');
    }
}
