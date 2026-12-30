<?php

declare(strict_types=1);

namespace Reklamova\Cms\Updates;

use Reklamova\Cms\Database\ConnectionFactory;
use Reklamova\Cms\Support\Config;

/** Otwiera stronę tak jak gość, przed aktualizacją i po niej, i porównuje wynik. */
final class SiteProbe
{
    private const ERROR_MARKERS = ['<b>Fatal error</b>', 'PHP Fatal error', '<b>Parse error</b>', 'Uncaught Error', 'Uncaught Exception'];

    /** @param null|callable(string,string):array{status:int,body:string} $fetch podmieniane w testach */
    public function __construct(private array $container, private $fetch = null)
    {
    }

    /** @return array<string, array{status:int, complete:bool}> strony, które przed aktualizacją działają */
    public function baseline(): array
    {
        $working = [];
        foreach ($this->urls() as $url) {
            $result = $this->inspect($url, '');
            if ($result['status'] >= 200 && $result['status'] < 400 && !$result['error']) {
                $working[$url] = ['status' => $result['status'], 'complete' => $result['complete']];
            }
        }

        return $working;
    }

    /**
     * @param array<string, array{status:int, complete:bool}> $baseline
     * @return string[] opis stron, które przestały działać
     */
    public function regressions(array $baseline, string $token): array
    {
        $broken = [];
        if ($baseline !== [] && $this->fetch === null) {
            // Pierwsze wejście każe serwerowi WWW wczytać nowe pliki, dopiero kolejne je sprawdzają.
            $this->request((string) array_key_first($baseline), $token);
            sleep(4);
        }
        foreach ($baseline as $url => $before) {
            for ($attempt = 1; $attempt <= 3; $attempt++) {
                $now = $this->inspect($url, $token);
                $ok = $now['status'] === $before['status'] && !$now['error'] && ($now['complete'] || !$before['complete']);
                if ($ok) {
                    continue 2;
                }
                if ($attempt < 3 && $this->fetch === null) {
                    sleep(3);
                }
            }
            $broken[] = $url . ' (HTTP ' . $now['status'] . ($now['error'] ? ', błąd PHP' : '') . ')';
        }

        return $broken;
    }

    /** @return string[] */
    private function urls(): array
    {
        $config = new Config($this->container);
        $base = rtrim((string) $config->get('app', 'url', ''), '/');
        if ($base === '' && !empty($_SERVER['HTTP_HOST'])) {
            $base = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' ? 'https://' : 'http://') . $_SERVER['HTTP_HOST'];
        }
        if (!preg_match('~^https?://~', $base)) {
            return [];
        }

        $urls = [$base . '/', $base . '/admin/login'];
        try {
            $pdo = (new ConnectionFactory($this->container))->make();
            foreach ($pdo->query('SELECT slug FROM cms_pages WHERE status = "published" AND slug <> "home" ORDER BY show_in_menu DESC, id LIMIT 4')->fetchAll(\PDO::FETCH_COLUMN) as $slug) {
                $urls[] = $base . '/' . implode('/', array_map('rawurlencode', explode('/', trim((string) $slug, '/'))));
            }
        } catch (\Throwable) {
            // Strona główna i logowanie wystarczą.
        }

        return array_values(array_unique($urls));
    }

    /** @return array{status:int, complete:bool, error:bool} */
    private function inspect(string $url, string $token): array
    {
        $response = $this->fetch !== null ? ($this->fetch)($url, $token) : $this->request($url, $token);
        $error = false;
        foreach (self::ERROR_MARKERS as $marker) {
            $error = $error || str_contains($response['body'], $marker);
        }

        return ['status' => $response['status'], 'complete' => stripos($response['body'], '</html>') !== false, 'error' => $error];
    }

    /** @return array{status:int, body:string} */
    private function request(string $url, string $token): array
    {
        $ch = curl_init($url . '?rkv-probe=' . bin2hex(random_bytes(4)));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 25,
            CURLOPT_USERAGENT => 'Reklamova CMS update check',
            CURLOPT_HTTPHEADER => $token !== '' ? [Maintenance::PROBE_HEADER . ': ' . $token] : [],
        ]);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        unset($ch);

        return ['status' => $body === false ? 0 : $status, 'body' => (string) $body];
    }
}
