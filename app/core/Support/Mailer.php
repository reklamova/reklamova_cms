<?php

declare(strict_types=1);

namespace Reklamova\Cms\Support;

final class Mailer
{
    private array $mail;
    private array $app;

    public function __construct(private array $container)
    {
        $config = new Config($container);
        $this->mail = $config->load('mail');
        $this->app = $config->load('app');
    }

    public function send(string $to, string $subject, string $message): bool
    {
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        $from = $this->fromAddress();
        $fromName = (string) ($this->mail['from_name'] ?? $this->app['name'] ?? 'Reklamova CMS');
        $headers = [
            'MIME-Version: 1.0',
            'Content-Type: text/plain; charset=UTF-8',
            'From: ' . $this->encodeHeader($fromName) . ' <' . $from . '>',
            'Reply-To: ' . $from,
            'X-Mailer: Reklamova CMS',
        ];

        if (!function_exists('mail')) {
            return false;
        }
        $sender = $this->envelopeSender($from);

        return $sender !== ''
            ? @mail($to, $this->encodeHeader($subject), $message, implode("\r\n", $headers), '-f' . $sender)
            : @mail($to, $this->encodeHeader($subject), $message, implode("\r\n", $headers));
    }

    /** Nadawca koperty (SPF, zwroty) tylko dla skonfigurowanego adresu w domenie strony. */
    private function envelopeSender(string $from): string
    {
        $host = strtolower((string) parse_url((string) ($this->app['url'] ?? ''), PHP_URL_HOST));
        $host = preg_replace('/^www\./', '', $host);
        $domain = strtolower(substr((string) strrchr($from, '@'), 1));

        return PHP_OS_FAMILY !== 'Windows'
            && $from === (string) ($this->mail['from'] ?? '')
            && preg_match('/^[A-Za-z0-9._+-]+@[A-Za-z0-9.-]+$/D', $from) === 1
            && $host !== '' && $domain === $host ? $from : '';
    }

    private function fromAddress(): string
    {
        $configured = (string) ($this->mail['from'] ?? '');
        if (filter_var($configured, FILTER_VALIDATE_EMAIL)) {
            return $configured;
        }

        $host = parse_url((string) ($this->app['url'] ?? ''), PHP_URL_HOST);
        $host = is_string($host) && $host !== '' ? preg_replace('/^www\./', '', $host) : 'reklamova.pl';

        return 'noreply@' . $host;
    }

    private function encodeHeader(string $value): string
    {
        $value = str_replace(["\r", "\n"], '', $value);
        if (preg_match('/[^\x20-\x7E]/', $value) === 1) {
            return '=?UTF-8?B?' . base64_encode($value) . '?=';
        }

        return $value;
    }
}
