<?php

namespace ESolution\LaravelEmail\Notifications;

use ElgiborSolution\Support\Contracts\ApiException;
use RuntimeException;

/** EmailChannel failure (reported via NotificationFailed; only transient ones are thrown). Messages never contain credentials. */
class EmailNotificationException extends RuntimeException implements ApiException
{
    public const INVALID_ADDRESS = 'EMAIL_INVALID_ADDRESS';

    public const HEADER_REJECTED = 'EMAIL_HEADER_REJECTED';

    /** The message has neither html nor text content. */
    public const INVALID_MESSAGE = 'EMAIL_INVALID_MESSAGE';

    /** Transient provider failure (5xx, 429, 401/403 credentials, timeout, connection error): thrown so the queue retries. */
    public const SEND_FAILED = 'EMAIL_SEND_FAILED';

    /** Permanent provider rejection (other 4xx, unknown provider, SDK input error): not retried. */
    public const SEND_REJECTED = 'EMAIL_SEND_REJECTED';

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
        return in_array($this->code_, [self::SEND_FAILED, self::SEND_REJECTED], true) ? 502 : 422;
    }

    /** Worth retrying: only SEND_FAILED. */
    public function transient(): bool
    {
        return $this->code_ === self::SEND_FAILED;
    }
}
