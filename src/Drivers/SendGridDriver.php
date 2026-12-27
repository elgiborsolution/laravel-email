<?php

namespace ESolution\LaravelEmail\Drivers;

use ESolution\LaravelEmail\Contracts\MailDriver;
use SendGrid;
use SendGrid\Mail\Mail;
use RuntimeException;
use Throwable;

class SendGridDriver implements MailDriver
{
    protected array $config;
    /** @var (\Closure(Mail, array): \SendGrid\Response)|null Test seam (SendGridFake); null = real SendGrid API. */
    protected ?\Closure $transport;

    public function __construct(array $config, ?\Closure $transport = null)
    {
        $this->config = $config;
        $this->transport = $transport;
    }

    public function send(array $message): array
    {
        $email = new Mail();
        $from = $message['from'] ?? [
            'email' => $this->config['from_email'] ?? 'no-reply@example.com',
            'name'  => $this->config['from_name']  ?? 'No Reply',
        ];
        $email->setFrom($from['email'], $from['name'] ?? null);
        $email->setSubject($message['subject'] ?? '');

        foreach (($message['to'] ?? []) as $rcpt) {
            $email->addTo($rcpt['email'], $rcpt['name'] ?? null);
        }

        if (!empty($message['html'])) $email->addContent('text/html', $message['html']);
        if (!empty($message['text'])) $email->addContent('text/plain', $message['text']);

        if (!empty($message['headers'])) {
            foreach ($message['headers'] as $k=>$v) $email->addHeader($k, $v);
        }

        if (!empty($message['custom_args'])) {
            foreach ($message['custom_args'] as $k=>$v) $email->addCustomArg($k, (string)$v);
        }

        if (!empty($this->config['sandbox_mode'])) {
            $email->setMailSettings([ 'sandbox_mode' => ['enable' => true] ]);
        }

        $options = ['curl' => [
            CURLOPT_TIMEOUT => (int) ($this->config['timeout'] ?? 30),
            CURLOPT_CONNECTTIMEOUT => (int) ($this->config['connect_timeout'] ?? 10),
        ]];
        if (!empty($this->config['host'])) {
            $options['host'] = $this->config['host'];
        }

        try {
            $resp = $this->transport
                ? ($this->transport)($email, $options)
                : (new SendGrid($this->config['api_key'] ?? '', $options))->send($email);
        } catch (Throwable $e) {
            // Message only (no request/credentials); the caller must not mark the recipient as sent.
            throw new RuntimeException('SendGrid request failed: '.$e->getMessage(), 0);
        }
        if ($resp->statusCode() < 200 || $resp->statusCode() >= 300) {
            // Code = HTTP status, so callers can tell permanent (4xx) from transient (429, 5xx) rejections.
            throw new RuntimeException('SendGrid rejected the message (HTTP '.$resp->statusCode().').', $resp->statusCode());
        }

        foreach ($resp->headers(true) as $name => $value) {
            if (strcasecmp($name, 'X-Message-Id') === 0) {
                return ['provider_message_id' => $value];
            }
        }
        return ['provider_message_id' => null];
    }
}
