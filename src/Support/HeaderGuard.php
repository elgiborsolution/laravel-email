<?php

namespace ESolution\LaravelEmail\Support;

/** Header-injection guard shared by the broadcast API and the notification channel. */
final class HeaderGuard
{
    /** Values that end up in mail headers (addresses, names, subject, header values) must not contain CR/LF. */
    public const NO_CRLF = '/[\r\n]/';

    /** Custom headers must not override addressing, content or headers the package sets itself. */
    public static function allowedName(string $name): bool
    {
        if (!preg_match('/^[A-Za-z0-9-]+$/', $name)) {
            return false;
        }
        $reserved = '/^(from|to|cc|bcc|reply-to|subject|content-.*|mime-version|return-path|sender'
            .(config('esolution_email.list_unsubscribe') ? '|list-unsubscribe|list-unsubscribe-post' : '').')$/i';

        return !preg_match($reserved, $name);
    }
}
