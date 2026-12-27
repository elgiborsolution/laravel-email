<?php

namespace ESolution\LaravelEmail\Notifications;

use ElgiborSolution\Support\Contracts\ApiException;
use RuntimeException;

/** Raised by EmailChannel (after NotificationFailed is dispatched). Messages never contain credentials. */
class EmailNotificationException extends RuntimeException implements ApiException
{
    public const INVALID_ADDRESS = 'EMAIL_INVALID_ADDRESS';

    public const HEADER_REJECTED = 'EMAIL_HEADER_REJECTED';

    public const SEND_FAILED = 'EMAIL_SEND_FAILED';

    public function __construct(string $message, private string $code_, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public function errorCode(): string
    {
        return $this->code_;
    }

    public function status(): int
    {
        return $this->code_ === self::SEND_FAILED ? 502 : 422;
    }
}
