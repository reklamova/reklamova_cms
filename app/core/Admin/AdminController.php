<?php

declare(strict_types=1);

namespace Reklamova\Cms\Admin;

use Reklamova\Cms\Auth\AuthManager;
use Reklamova\Cms\Auth\Csrf;
use Reklamova\Cms\Auth\PermissionManager;
use Reklamova\Cms\Central\CentralInstallationsService;
use Reklamova\Cms\Content\ContentRegistry;
use Reklamova\Cms\Database\ConnectionFactory;
use Reklamova\Cms\Database\Migrator;
use Reklamova\Cms\Health\HealthCheck;
use Reklamova\Cms\Logging\ActivityLogger;
use Reklamova\Cms\Modules\ModuleManager;
use Reklamova\Cms\Pages\PageRenderer;
use Reklamova\Cms\Pages\PageRepository;
use Reklamova\Cms\Support\Config;
use Reklamova\Cms\Support\Mailer;
use Reklamova\Cms\Support\Url;
use Reklamova\Cms\Themes\ThemeManager;
use Reklamova\Cms\Updates\UpdateClient;
use Reklamova\Cms\Updates\UpdateRunner;

final class AdminController
{
    private \PDO $pdo;
    private AuthManager $auth;
    private PermissionManager $permissions;
    private ActivityLogger $activity;
    private AdminView $view;
    private ModuleManager $modules;
    private EditorialMap $editorial;

    public function __construct(private array $container)
    {
        $this->pdo = (new ConnectionFactory($container))->make();
        $this->auth = new AuthManager($this->pdo);
        $this->permissions = new PermissionManager($this->pdo, $container);
        $this->activity = new ActivityLogger($this->pdo, (string) ($container['root_path'] ?? 'reklamova'));
        $this->modules = new ModuleManager($container);
        $this->view = new AdminView();
    }

    public function handle(): void
    {
        $path = Url::path();

        if ($path === '/admin/login') {
            $this->login();
            return;
        }

        if ($path === '/admin/forgot-password') {
            $this->forgotPassword();
            return;
        }

        if ($path === '/admin/logout' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            if (Csrf::verify($_POST['_csrf'] ?? null)) {
                $this->auth->logout();
            }
            Url::redirect('/admin/login');
        }

        $user = $this->auth->user();
        if (!$user) {
            Url::redirect('/admin/login');
        }

        // A module may register a child route in a technical section.
        if (!$this->permissions->isInternalUser($user) && preg_match('~^/admin/(?:installations|modules|themes|system|updates|health|backups|logs|diagnostics|privacy/(?:scripts|logs))(?:/|$)~D', $path)) {
            http_response_code(404);
            header('Cache-Control: no-store');
            echo 'Nie znaleziono strony.';
            return;
        }
        $extensions = $this->modules->adminExtensions($this->pdo);
        $this->editorial = new EditorialMap($this->pdo, $extensions, $this->permissions, $user);
        $this->view = new AdminView($extensions['nav'] ?? [], $this->permissions, $this->editorial->options());

        if (!$this->permissions->isInternalUser($user) && in_array($path, $this->view->editor('unused', []), true)) {
            $this->notFound($user);
            return;
        }
        $permission = $this->permissionForRoute($path);
        if ($permission !== null && !$this->permissions->can($user, $permission)) {
            $this->notFound($user);
            return;
        }

        if (str_starts_with($path, '/admin/installations') && !$this->centralPanelEnabled()) {
            $this->notFound($user);
            return;
        }

        match ($path) {
            '/admin', '/admin/' => $this->dashboard($user),
            '/admin/pages' => $this->pages($user),
            '/admin/pages/edit' => $this->editPage($user),
            '/admin/pages/preview' => $this->previewPage($user),
            '/admin/media' => $this->media($user),
            '/admin/settings' => $this->settings($user),
            '/admin/account' => $this->account($user),
            '/admin/modules' => $this->modules($user),
            '/admin/installations' => $this->installations($user),
            '/admin/installations/modules' => $this->installationModules($user),
            '/admin/themes' => $this->themes($user),
            '/admin/system' => $this->system($user),
            '/admin/updates' => $this->updates($user),
            '/admin/health' => $this->health($user),
            default => $this->handleModuleRoute($path, $user, $extensions),
        };
    }

    private function login(): void
    {
        $error = null;
        $config = new Config($this->container);
        $siteName = (string) $config->get('app', 'name', 'Klient');
        $clientName = (string) $config->get('app', 'client_name', $siteName);
        $clientLogo = (string) $config->get('app', 'client_logo', '');
        if ($this->isCentralCmsHost()) {
            $siteName = 'Reklamova CMS';
            $clientName = 'Reklamova CMS';
            $clientLogo = '';
        }

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            if (!Csrf::verify($_POST['_csrf'] ?? null)) {
                $error = 'Sesja formularza wygasła.';
            } elseif ($this->auth->attempt((string) ($_POST['email'] ?? ''), (string) ($_POST['password'] ?? ''))) {
                Url::redirect('/admin');
            } else {
                $error = 'Nieprawidłowy e-mail lub hasło.';
            }
        }

        $errorHtml = $error ? '<div class="error">' . htmlspecialchars($error, ENT_QUOTES) . '</div>' : '';
        $clientBrand = $clientLogo !== ''
            ? '<img class="login-client-logo" src="' . htmlspecialchars($clientLogo, ENT_QUOTES) . '" alt="' . htmlspecialchars($clientName, ENT_QUOTES) . '">'
            : '<span class="login-client-text">' . htmlspecialchars($clientName, ENT_QUOTES) . '</span>';
        $content = '<main class="auth-screen">'
            . '<section class="auth-card-wrap">'
            . '<div class="auth-brand">' . $clientBrand . '<span class="auth-brand-x">x</span><img class="auth-reklamova-logo" src="/assets/core/reklamova-logo.svg" alt="Reklamova"></div>'
            . '<section class="auth-card"><span class="auth-eyebrow">Panel administracyjny</span><h1>Zaloguj się</h1>' . $errorHtml
            . '<form method="post" class="auth-form">' . Csrf::field()
            . '<label>E-mail<input type="email" name="email" autocomplete="username" required></label>'
            . '<label>Hasło<input type="password" name="password" autocomplete="current-password" required></label>'
            . '<button>Zaloguj się</button></form>'
            . '<a class="auth-forgot" href="/admin/forgot-password">Nie pamiętam hasła</a></section></section>'
            . '<div class="auth-corner"><img src="/assets/core/reklamova-logo.svg" alt="Reklamova"><span>Panel obsługuje</span></div>'
            . '<span class="auth-copy">&copy; reklamova.pl</span>'
            . '</main>';

        (new AdminView())->render('Logowanie', $content);
    }

    private function forgotPassword(): void
    {
        $notice = null;
        $error = null;
        $config = new Config($this->container);
        $siteName = (string) $config->get('app', 'name', 'Reklamova CMS');
        $siteUrl = rtrim((string) $config->get('app', 'url', ''), '/');
        $clientName = (string) $config->get('app', 'client_name', $siteName);
        $clientLogo = (string) $config->get('app', 'client_logo', '');
        if ($this->isCentralCmsHost()) {
            $siteName = 'Reklamova CMS';
            $clientName = 'Reklamova CMS';
            $clientLogo = '';
        }

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            if (!Csrf::verify($_POST['_csrf'] ?? null)) {
                $error = 'Sesja formularza wygasła. Spróbuj ponownie.';
            } else {
                $email = trim((string) ($_POST['email'] ?? ''));
                if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    $error = 'Podaj poprawny adres e-mail.';
                } elseif ($this->passwordResetAllowed()) {
                    $this->handlePasswordResetRequest($email, $siteName, $siteUrl);
                    $_SESSION['last_password_reset_request_at'] = time();
                    $notice = 'Jeśli ten adres jest przypisany do aktywnego konta, wysłaliśmy na niego tymczasowe hasło.';
                } else {
                    $notice = 'Jeśli ten adres jest przypisany do aktywnego konta, wyślemy na niego tymczasowe hasło. Spróbuj ponownie za chwilę.';
                }
            }
        }

        $message = $notice ? '<div class="notice">' . htmlspecialchars($notice, ENT_QUOTES) . '</div>' : '';
        $errorHtml = $error ? '<div class="error">' . htmlspecialchars($error, ENT_QUOTES) . '</div>' : '';
        $clientBrand = $clientLogo !== ''
            ? '<img class="login-client-logo" src="' . htmlspecialchars($clientLogo, ENT_QUOTES) . '" alt="' . htmlspecialchars($clientName, ENT_QUOTES) . '">'
            : '<span class="login-client-text">' . htmlspecialchars($clientName, ENT_QUOTES) . '</span>';
        $content = '<main class="auth-screen">'
            . '<section class="auth-card-wrap">'
            . '<div class="auth-brand">' . $clientBrand . '<span class="auth-brand-x">x</span><img class="auth-reklamova-logo" src="/assets/core/reklamova-logo.svg" alt="Reklamova"></div>'
            . '<section class="auth-card"><span class="auth-eyebrow">Reset hasła</span><h1>Nie pamiętasz hasła?</h1>' . $message . $errorHtml
            . '<p class="auth-help">Wpisz e-mail administratora. Jeśli konto istnieje, wyślemy jednorazowe tymczasowe hasło do logowania.</p>'
            . '<form method="post" class="auth-form">' . Csrf::field()
            . '<label>E-mail<input type="email" name="email" autocomplete="username" required></label>'
            . '<button>Wyślij tymczasowe hasło</button></form>'
            . '<a class="auth-forgot" href="/admin/login">Wróć do logowania</a></section></section>'
            . '<div class="auth-corner"><img src="/assets/core/reklamova-logo.svg" alt="Reklamova"><span>Panel obsługuje</span></div>'
            . '<span class="auth-copy">&copy; reklamova.pl</span>'
            . '</main>';

        (new AdminView())->render('Reset hasła', $content);
    }

    private function passwordResetAllowed(): bool
    {
        Csrf::startSession();
        $last = (int) ($_SESSION['last_password_reset_request_at'] ?? 0);

        return $last === 0 || (time() - $last) >= 60;
    }

    private function handlePasswordResetRequest(string $email, string $siteName, string $siteUrl): void
    {
        $user = $this->auth->activeUserByEmail($email);
        if (!$user) {
            return;
        }

        $temporaryPassword = $this->generateTemporaryPassword();
        $loginUrl = ($siteUrl !== '' ? $siteUrl : '') . '/admin/login';
        $subject = 'Tymczasowe hasło do panelu ' . $siteName;
        $body = "Dzień dobry,\n\n"
            . "otrzymaliśmy prośbę o reset hasła do panelu administracyjnego {$siteName}.\n\n"
            . "Login: {$user['email']}\n"
            . "Tymczasowe hasło: {$temporaryPassword}\n"
            . "Adres panelu: {$loginUrl}\n\n"
            . "Po zalogowaniu ustaw własne bezpieczne hasło. Jeśli to nie Ty prosisz o reset, skontaktuj się z administratorem Reklamova.\n\n"
            . "Reklamova CMS";

        if ((new Mailer($this->container))->send((string) $user['email'], $subject, $body)) {
            $this->auth->setTemporaryPassword((int) $user['id'], $temporaryPassword);
            $this->logSecurityEvent('admin_password_reset', (int) $user['id'], (string) $user['email']);
        }
    }

    private function isCentralCmsHost(): bool
    {
        $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));

        return $host === 'cms.reklamova.pl' || str_starts_with($host, 'cms.reklamova.pl:');
    }

    private function centralPanelEnabled(): bool
    {
        return $this->isCentralCmsHost() || (bool) (new Config($this->container))->get('app', 'central_panel_enabled', false);
    }

    private function generateTemporaryPassword(): string
    {
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789!@#$%';
        $password = '';
        $max = strlen($alphabet) - 1;
        for ($i = 0; $i < 16; $i++) {
            $password .= $alphabet[random_int(0, $max)];
        }

        return $password;
    }

    private function logSecurityEvent(string $event, int $userId, string $email): void
    {
        $logDir = $this->container['storage_path'] . '/logs';
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0775, true);
        }

        $entry = [
            'time' => date(DATE_ATOM),
            'event' => $event,
            'user_id' => $userId,
            'email_hash' => hash('sha256', strtolower($email)),
            'ip_hash' => hash('sha256', (string) ($_SERVER['REMOTE_ADDR'] ?? '')),
        ];

        @file_put_contents($logDir . '/security.log', json_encode($entry, JSON_UNESCAPED_SLASHES) . PHP_EOL, FILE_APPEND | LOCK_EX);
    }

    private function dashboard(array $user): void
    {
        $query = is_string($_GET['q'] ?? null) ? mb_substr(trim($_GET['q']), 0, 200) : '';
        if (($_GET['format'] ?? '') === 'json') {
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: private, no-store');
            echo json_encode(['html' => $this->foundHtml($query)], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            return;
        }

        $canPages = $this->permissions->can($user, 'manage_pages');
        $updateBody = (new UpdateClient($this->container))->cachedStatus()['result']['body'] ?? [];
        $notices = '';
        if (!empty($updateBody['update_available']) && $this->permissions->can($user, 'manage_updates')) {
            $latest = $this->h((string) ($updateBody['latest_version'] ?? 'nowa wersja'));
            $notices .= '<section class="panel update-card"><div><h2>Nowa wersja CMS jest gotowa</h2><p>Przed zmianą system wykona kopię bezpieczeństwa.</p></div><a class="button" href="/admin/updates">Przejdź do aktualizacji ' . $latest . '</a></section>';
        }

        // Każda pozycja mówi, co można zmienić. Kolejność od najczęstszych próśb klientów.
        $actions = [];
        $pageNames = implode(', ', array_slice(array_values(array_filter(array_map(static fn(array $page): string => isset($page['editor_url']) || ($page['slug'] ?? '') === 'home' ? '' : (string) $page['title'], $this->editorial->standardPages()))), 0, 3));
        $home = $this->view->editor('home');
        $homePage = $this->editorial->pages()['/'] ?? null;
        if (!$home && $homePage && !isset($homePage['editor_url'])) {
            $home = '/admin/pages/edit?id=' . (int) $homePage['id'];
        }
        $offer = [
            $home && ($homePage && !isset($homePage['editor_url']) && $canPages || $this->editorial->allowed($home)) ? [$home, 'Strona główna', 'Pierwsza strona witryny: nagłówek, zdjęcia, opis firmy.'] : null,
            $canPages ? ['/admin/pages', 'Podstrony', $pageNames !== '' ? 'Teksty i zdjęcia na stronach: ' . $pageNames . '.' : 'Teksty i zdjęcia na stronach takich jak „O nas” czy „Kontakt”.'] : null,
            ['/admin/catalog/products', 'Produkty', 'Nazwy, opisy, zdjęcia i parametry produktów.'],
            ['/admin/business/services', 'Oferta i usługi', 'Opisy tego, co robi Twoja firma.'],
            ['/admin/business/cases', 'Realizacje', 'Zdjęcia i opisy wykonanych prac.'],
            ['/admin/business/faqs', 'Najczęstsze pytania', 'Pytania klientów i Twoje odpowiedzi.'],
            $this->moduleActive('mero') ? ['/admin/mero/articles', 'Poradnik', 'Artykuły i porady dla klientów.'] : ['/admin/knowledge', 'Poradnik', 'Artykuły i porady dla klientów.'],
        ];
        if ($this->permissions->can($user, 'manage_media')) {
            $offer[] = ['/admin/media', 'Zdjęcia i pliki', 'Wszystkie zdjęcia wgrane na stronę. Tu dodasz nowe.'];
        }
        // Ekrany modułów klienta, których rdzeń nie zna, też mają swoje miejsce na starcie.
        foreach ($this->view->contentNavigation($user) as $href => $label) {
            $offer[] = [$href, $label, 'Dodaj, popraw lub usuń wpisy.'];
        }
        foreach (array_filter($offer) as [$href, $title, $description]) {
            $core = in_array($href, ['/admin/pages', '/admin/media', $home], true);
            if (!isset($actions[$href]) && ($core || $this->editorial->allowed($href)) && !in_array($title, array_column($actions, 'title'), true)) {
                $actions[$href] = ['title' => $title, 'html' => $this->quickAction($href, $title, $description)];
            }
        }
        // Osiem kafli to dwa równe rzędy; reszta zostaje w menu.
        $cards = implode('', array_slice(array_column($actions, 'html'), 0, 8));

        $unread = $this->view->editor('unread');
        $leads = $this->moduleActive('mero') && !$this->moduleActive('leads') ? '/admin/mero/leads' : '/admin/leads';
        $inquiries = $this->editorial->allowed($leads) ? $this->inquiriesHtml($leads) : '';
        if ($inquiries === '' && $this->editorial->allowed($leads)) {
            $new = $unread && $leads === '/admin/leads' ? (int) $unread() : 0;
            $cards .= $this->quickAction($leads, 'Zapytania od klientów', $new > 0 ? 'Nowe wiadomości: ' . $new : 'Wiadomości wysłane przez formularz na stronie.');
        }

        if ($cards === '') {
            $cards = '<div class="quick-card quick-card--empty"><b>To konto nie ma jeszcze dostępu do edycji</b><span>Napisz do Reklamova, żeby je włączyć.</span></div>';
        }

        $first = trim(explode(' ', trim((string) ($user['name'] ?? '')))[0]);
        $hello = $first !== '' && !str_contains($first, '@') ? 'Dzień dobry, ' . $first : 'Dzień dobry';
        $chips = '';
        foreach (array_slice(array_filter($this->editorial->standardPages(), static fn(array $page): bool => ($page['status'] ?? '') === 'published'), 0, 4, true) as $page) {
            $chips .= '<a href="' . $this->h($page['editor_url'] ?? '/admin/pages/edit?id=' . (int) $page['id']) . '">' . $this->h(($page['slug'] ?? '') === 'home' ? 'Strona główna' : (string) $page['title']) . '</a>';
        }
        $address = (string) (new Config($this->container))->get('app', 'url', '');
        $address = preg_replace('~^https?://(?:www\.)?|/$~', '', $address) ?: (string) ($_SERVER['HTTP_HOST'] ?? '');
        $content = $notices
            . '<section class="hero' . ($query !== '' ? ' is-searching' : '') . '"><div class="hero-copy"><p class="hero-hello">' . $this->h($hello) . '</p><h1>Co chcesz dziś zmienić na stronie?</h1>'
            . '<form method="get" action="/admin" class="find-box" data-find role="search">' . AdminView::icon('search')
            . '<input type="search" name="q" value="' . $this->h($query) . '" aria-label="Szukaj tekstu, strony lub produktu" placeholder="Wpisz tekst ze strony" autocomplete="off"><button>Szukaj</button></form>'
            . '<p class="hero-hint">Skopiuj kilka słów ze swojej strony. Pokażemy, gdzie je poprawić.</p>'
            . ($chips !== '' ? '<div class="hero-chips"><span>Szybkie przejście</span>' . $chips . '</div>' : '') . '</div>'
            // Podgląd bez skryptów: nie nabija statystyk odwiedzin i nie pokazuje okna cookies.
            . '<div class="hero-site"><div class="hero-window"><div class="hero-window__bar"><i></i><i></i><i></i><span>' . $this->h($address) . '</span></div>'
            . '<div class="hero-window__view"><iframe src="/" title="Podgląd strony głównej" sandbox="allow-same-origin" tabindex="-1" aria-hidden="true" data-site-preview></iframe></div></div>'
            . ($home ? '<a class="button" href="' . $this->h($home) . '">Edytuj stronę główną</a>' : '') . '</div></section>'
            . '<div data-found aria-live="polite">' . ($query !== '' ? $this->foundHtml($query) : '') . '</div>'
            . '<section class="quick-panel"><h2>Wybierz, co chcesz poprawić</h2><div class="quick-grid">' . $cards . '</div></section>'
            . '<div class="start-columns">' . $this->recentHtml() . $inquiries . '</div>';

        $this->view->render('Start', $content, $user);
    }

    /** Ostatnio zmieniane treści, które to konto może edytować. */
    private function recentHtml(): string
    {
        $sources = [
            ['/admin/pages', '/admin/pages/edit', 'cms_pages', 'title', 'featured_image', 'Podstrona'],
            ['/admin/catalog/products', '/admin/catalog/products', 'catalog_products', 'name', 'featured_image', 'Produkt'],
            ['/admin/knowledge', '/admin/knowledge', 'knowledge_articles', 'title', 'cover_image', 'Poradnik'],
            ['/admin/business/cases', '/admin/business/cases', 'business_case_studies', 'title', 'cover_image', 'Realizacja'],
            ['/admin/business/services', '/admin/business/services', 'business_services', 'title', 'featured_image', 'Usługa'],
            ['/admin/mero/articles', '/admin/mero/articles', 'mero_articles', 'title', 'cover_image', 'Poradnik'],
        ];
        $items = [];
        foreach ($sources as [$screen, $edit, $table, $name, $image, $label]) {
            if ($screen === '/admin/pages' ? !$this->permissions->can($this->auth->user() ?? [], 'manage_pages') : !$this->editorial->allowed($screen)) {
                continue;
            }
            try {
                foreach ($this->pdo->query("SELECT id, $name AS title, $image AS image, updated_at FROM $table ORDER BY updated_at DESC LIMIT 5")->fetchAll() as $row) {
                    $items[] = $row + ['href' => $edit . '?id=' . (int) $row['id'], 'label' => $label, 'screen' => $screen];
                }
            } catch (\PDOException) {
                continue; // moduł bez tej tabeli albo ze starszą budową
            }
        }
        usort($items, static fn(array $a, array $b): int => strcmp((string) $b['updated_at'], (string) $a['updated_at']));
        $html = '';
        foreach (array_slice($items, 0, 5) as $item) {
            $html .= '<li><a href="' . $this->h($item['href']) . '">' . AdminView::thumb((string) $item['image'], $item['screen'])
                . '<span><b>' . $this->h($item['title']) . '</b><small>' . $this->h($item['label']) . '</small></span><time>' . $this->h($this->ago((string) $item['updated_at'])) . '</time></a></li>';
        }

        return $html === '' ? '' : '<section class="panel recent"><h2>Ostatnio zmieniane</h2><ul>' . $html . '</ul></section>';
    }

    private function inquiriesHtml(string $screen): string
    {
        $table = $screen === '/admin/leads' ? 'cms_leads' : 'mero_leads';
        try {
            $months = [];
            for ($i = 5; $i >= 0; $i--) {
                $months[date('Y-m', strtotime("first day of -$i month"))] = 0;
            }
            $statement = $this->pdo->prepare("SELECT DATE_FORMAT(created_at, '%Y-%m') AS month, COUNT(*) AS total FROM $table WHERE created_at >= ? GROUP BY month");
            $statement->execute([array_key_first($months) . '-01']);
            foreach ($statement->fetchAll() as $row) {
                if (isset($months[$row['month']])) {
                    $months[$row['month']] = (int) $row['total'];
                }
            }
            $latest = $this->pdo->query("SELECT name, email, created_at, status FROM $table ORDER BY created_at DESC, id DESC LIMIT 3")->fetchAll();
        } catch (\PDOException) {
            return '';
        }
        $names = ['sty', 'lut', 'mar', 'kwi', 'maj', 'cze', 'lip', 'sie', 'wrz', 'paź', 'lis', 'gru'];
        $max = max(1, ...array_values($months));
        $bars = '';
        foreach ($months as $month => $total) {
            $label = $names[(int) substr($month, 5) - 1];
            $bars .= '<li' . ($month === date('Y-m') ? ' class="is-now"' : '') . '><b>' . $total . '</b><i style="height:' . max(4, (int) round($total / $max * 100)) . '%"></i><span>' . $label . '</span></li>';
        }
        $people = '';
        foreach ($latest as $row) {
            $name = $this->h(trim((string) ($row['name'] ?? '')) ?: (string) ($row['email'] ?? 'Klient'));
            $people .= '<li>' . AdminView::avatar($name) . '<span><b>' . $name . '</b><small>' . $this->h((string) ($row['email'] ?? '')) . '</small></span>'
                . (($row['status'] ?? '') === 'new' ? '<em class="pill pill--new">Nowe</em>' : '<time>' . $this->h($this->ago((string) $row['created_at'])) . '</time>') . '</li>';
        }

        return '<section class="panel inquiries"><header><div><h2>Zapytania od klientów</h2><p>Ostatnie 6 miesięcy</p></div><strong>' . array_sum($months) . '</strong></header>'
            . '<ol class="bars" aria-label="Liczba zapytań w miesiącu">' . $bars . '</ol>'
            . ($people !== '' ? '<ul class="people">' . $people . '</ul>' : '<p>Nie ma jeszcze żadnych wiadomości. Pojawią się tu, gdy ktoś wypełni formularz na stronie.</p>')
            . '<a class="button secondary" href="' . $this->h($screen) . '">Zobacz wszystkie zapytania</a></section>';
    }

    private function countTable(string $table): int
    {
        try {
            return (int) $this->pdo->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
        } catch (\PDOException) {
            return 0;
        }
    }

    private function ago(string $date): string
    {
        $time = strtotime($date);
        if (!$time) {
            return '';
        }
        $days = (int) round((strtotime('today') - strtotime('today', $time)) / 86400);

        return $days <= 0 ? 'dziś, ' . date('H:i', $time) : ($days === 1 ? 'wczoraj' : ($days < 7 ? $days . ' dni temu' : date('d.m.Y', $time)));
    }

    private function foundHtml(string $query): string
    {
        if (mb_strlen($query) < 2) {
            return '';
        }
        $items = $this->editorial->search($query);
        if ($items === []) {
            return '<p class="find-hint"><b>Nie znaleźliśmy tego tekstu.</b> Spróbuj wpisać tylko dwa lub trzy słowa z tego zdania.</p>';
        }
        $mark = fn(string $text): string => preg_replace('~' . preg_quote($this->h($query), '~') . '~iu', '<mark>$0</mark>', $this->h($text), 1) ?? $this->h($text);
        $html = '';
        foreach ($items as $item) {
            $link = $item['snippet'] !== '' ? $item['edit'] . (str_contains($item['edit'], '?') ? '&' : '?') . 'find=' . rawurlencode($query) : $item['edit'];
            $html .= '<li><a href="' . $this->h($link) . '"><b>' . $mark($item['title']) . '</b><span>' . $this->h($item['group']) . ($item['status'] === 'published' ? '' : ' (szkic)') . '</span>'
                . ($item['snippet'] !== '' ? '<em>' . $mark($item['snippet']) . '</em>' : '') . '</a></li>';
        }

        return '<ul class="found">' . $html . '</ul>';
    }

    private function pages(array $user): void
    {
        $repo = new PageRepository($this->pdo);
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_POST['action'] ?? '') === 'menu') {
            $this->toggleMenu($user, $repo);
            return;
        }
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && Csrf::verify($_POST['_csrf'] ?? null)) {
            $action = (string) ($_POST['action'] ?? '');
            $pageId = (int) ($_POST['id'] ?? 0);
            if ($action === 'duplicate') {
                $repo->duplicate($pageId, (int) $user['id']);
            }
            if ($action === 'delete') {
                $repo->delete($pageId);
            }
            Url::redirect('/admin/pages');
        }

        $rows = $this->editorial->standardPages();
        if ($menuPaths=$this->view->editor('menu_paths')) {
            $paths=$menuPaths();
            foreach ($rows as $url=>$item) {
                $rows[$url]['show_in_menu']=in_array($url,$paths,true);
            }
        }
        $mapLink=$this->view->editor('sitemap');
        $mapButton=$mapLink && $this->editorial->allowed($mapLink) ? '<a class="button secondary" href="'.$this->h($mapLink).'">Mapa witryny</a>' : '';
        $summary = '<section class="panel system-hero"><div><p>' . ($mapButton ? 'Kliknij stronę, którą chcesz zmienić. Pozostałe adresy znajdziesz na mapie witryny.' : 'Kliknij stronę, którą chcesz zmienić.') . '</p></div><div class="actions">' . $mapButton . '<a class="button" href="/admin/pages/edit">Dodaj stronę</a></div></section>';
        $body = '';
        foreach ($rows as $row) {
            $url = '/' . trim((string) ($row['slug'] ?? ''), '/');
            $url = $url === '/home' ? '/' : $url;
            $name = isset($row['editor_url']) || $url !== '/' ? (string) ($row['title'] ?? '') : 'Strona główna';
            $menu = $this->menuSwitchable($row)
                ? '<td class="menu-cell"><label class="switch"><input type="checkbox" role="switch" data-menu-url="' . $this->h($url) . '" aria-label="Pokaż w menu strony: ' . $this->h($name) . '"' . (!empty($row['show_in_menu']) ? ' checked' : '') . '><span>W menu</span></label></td>'
                : '<td class="minor">' . (!empty($row['show_in_menu']) ? 'W menu' : '') . '</td>';
            $see = ($row['status'] ?? '') === 'published' ? '<a class="button secondary" target="_blank" rel="noopener" href="' . $this->h($url) . '">Zobacz na stronie</a>' : '';
            if (isset($row['editor_url'])) {
                $body .= '<tr><td>' . AdminView::thumb('', (string) $row['editor_url']) . '<b>' . $this->h($row['title']) . '</b><br><small>' . $this->h($url) . '</small></td><td>' . $this->h($row['group']) . '</td>' . $menu . '<td>' . $this->statusPill($row['status']) . '</td>'
                    . '<td><div class="actions"><a class="button secondary" href="' . $this->h($row['editor_url']) . '">Edytuj</a>' . $see . '</div></td></tr>';
                continue;
            }
            $body .= '<tr><td>' . AdminView::thumb((string) ($row['featured_image'] ?? ''), $url === '/' ? '/admin' : '/admin/pages') . '<b>' . $this->h($url === '/' ? 'Strona główna' : ($row['title'] ?? '')) . '</b><br><small>' . $this->h($url) . '</small></td><td>Podstrona</td>' . $menu . ''
                . '<td>' . $this->statusPill((string) ($row['status'] ?? 'draft')) . '</td>'
                . '<td><div class="actions">'
                . '<a class="button secondary" href="/admin/pages/edit?id=' . (int) $row['id'] . '">Edytuj</a>'
                . ($see ?: '<a class="button secondary" href="/admin/pages/preview?id=' . (int) $row['id'] . '" target="_blank" rel="noopener">Podgląd</a>')
                . '<form method="post">' . Csrf::field() . '<input type="hidden" name="action" value="duplicate"><input type="hidden" name="id" value="' . (int) $row['id'] . '"><button class="secondary">Duplikuj</button></form>'
                . ((string) ($row['slug'] ?? '') !== 'home' ? '<form method="post" onsubmit="return confirm(\'Usunąć tę stronę?\')">' . Csrf::field() . '<input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="' . (int) $row['id'] . '"><button class="secondary">Usuń</button></form>' : '')
                . '</div></td></tr>';
        }

        $filter = count($rows) > 6 ? '<div class="rkv-toolbar list-toolbar"><label>Znajdź stronę<input type="search" data-filter-table placeholder="Nazwa lub adres"></label></div>' : '';
        $content = $summary . '<section class="panel">' . $filter . '<table class="page-table" data-csrf="' . $this->h(Csrf::token()) . '"><thead><tr><th>Strona</th><th>Rodzaj</th><th>W menu</th><th>Widoczność</th><th></th></tr></thead><tbody>' . ($body ?: '<tr><td colspan="5">Nie ma jeszcze żadnej podstrony. Dodaj pierwszą.</td></tr>') . '</tbody></table></section>';

        if (!$this->permissions->canManageTechnicalSettings($user)) {
            $content = '<div class="client-simple-page-list">' . $content . '</div>';
        }

        $this->view->render('Podstrony', $content, $user);
    }

    /** Menu trzymane w module klienta zmienia tylko ten moduł, przez hak menu_toggle. */
    private function menuSwitchable(array $row): bool
    {
        if ($this->view->editor('menu_toggle')) {
            $switchable = $this->view->editor('menu_switchable');
            $slug = trim((string) ($row['slug'] ?? ''), '/');

            return !$switchable || $switchable($slug === 'home' || $slug === '' ? '/' : '/' . $slug);
        }

        return !$this->view->editor('menu_paths') && !isset($row['editor_url']) && isset($row['id']);
    }

    private function toggleMenu(array $user, PageRepository $repo): void
    {
        $answer = static function (int $status, array $body): void {
            http_response_code($status);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: private, no-store');
            echo json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        };
        if (!Csrf::verify(is_string($_POST['_csrf'] ?? null) ? $_POST['_csrf'] : null)) {
            $answer(419, ['error' => 'Sesja wygasła. Odśwież stronę i spróbuj ponownie.']);
            return;
        }
        $url = is_string($_POST['url'] ?? null) ? $_POST['url'] : '';
        $row = $this->editorial->standardPages()[$url] ?? null;
        if (!$row || !$this->menuSwitchable($row)) {
            $answer(404, ['error' => 'Tej strony nie można przełączyć z listy.']);
            return;
        }
        $visible = ($_POST['visible'] ?? '') === '1';
        try {
            if ($hook = $this->view->editor('menu_toggle')) {
                $hook($url, (string) $row['title'], $visible, $user);
            } else {
                $repo->setMenuVisibility((int) $row['id'], $visible);
            }
        } catch (\InvalidArgumentException $exception) {
            $answer(422, ['error' => $exception->getMessage()]);
            return;
        } catch (\Throwable $exception) {
            error_log('CMS menu toggle: ' . $exception->getMessage());
            $answer(500, ['error' => 'Nie udało się zapisać. Spróbuj ponownie.']);
            return;
        }
        $this->activity->log($user, 'page.menu', 'page', isset($row['id']) ? (int) $row['id'] : null, null, ['url' => $url, 'visible' => $visible]);
        $draft = $visible && ($row['status'] ?? '') !== 'published';
        $answer(200, ['message' => $draft ? 'Zapisano. Strona pojawi się w menu, gdy ją opublikujesz.' : ($visible ? 'Zapisano. Strona jest w menu.' : 'Zapisano. Strona zniknęła z menu.')]);
    }

    private function editPage(array $user): void
    {
        $repo = new PageRepository($this->pdo);
        $id = isset($_GET['id']) && $_GET['id'] !== '' ? (int) $_GET['id'] : null;
        $error = '';

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            if (!Csrf::verify($_POST['_csrf'] ?? null)) {
                $error = 'Sesja formularza wygasła. Spróbuj ponownie.';
            } else {
                try {
                    if (($_POST['action'] ?? '') === 'restore_revision') {
                        $restoredId = $repo->restoreRevision((int) ($_POST['revision_id'] ?? 0), (int) $user['id']);
                        Url::redirect('/admin/pages/edit?id=' . (int) ($restoredId ?: $id));
                    }

                    $beforePage = $id ? $repo->find($id) : null;
                    $this->preserveRestrictedPageFields($_POST, $beforePage, $user);
                    if (isset($_POST['_studio']) && empty($_POST['_complete'])) {
                        throw new \InvalidArgumentException('Nie przesłano całego formularza. Nic nie zapisano.');
                    }
                    $candidate = $repo->draft($_POST,$beforePage);
                    $slug = $candidate['slug'];
                    $url = $slug==='home' ? '/' : '/'.trim($slug,'/');
                    if (isset($this->editorial->pages()[$url]['editor_url']) || ($this->view->editor('reserved') && ($this->view->editor('reserved'))($url))) {
                        throw new \InvalidArgumentException('Ten adres ma już własny edytor. Wybierz inny adres.');
                    }
                    if (($_POST['action'] ?? '')==='preview') {
                        $this->previewPage($user,$candidate);
                        return;
                    }
                    $savedId = $repo->save($_POST, $id, (int) $user['id']);
                    $this->activity->log($user, $id ? 'page.updated' : 'page.created', 'page', $savedId, $beforePage, ['title' => $_POST['title'] ?? '', 'status' => $_POST['status'] ?? 'draft']);
                    Url::redirect('/admin/pages/edit?id=' . $savedId . '&saved=1');
                } catch (\Throwable $exception) {
                    $error = $exception instanceof \InvalidArgumentException ? $exception->getMessage() : 'Nie zapisano strony. Sprawdź, czy podany adres jest wolny.';
                }
            }
        }

        $page = [
            'title' => '',
            'slug' => '',
            'excerpt' => '',
            'content' => '',
            'status' => 'draft',
            'template' => 'default',
            'meta_title' => '',
            'meta_description' => '',
            'canonical_url' => '',
            'robots' => 'index,follow',
            'featured_image' => '',
            'og_image' => '',
            'parent_id' => '',
            'sort_order' => 100,
            'show_in_menu' => 0,
            'menu_label' => '',
            'published_at' => '',
            'blocks_json' => null,
            'settings_json' => null,
            'schema_json' => null,
            'form_config_json' => null,
            'cta_config_json' => null,
            'routing_priority' => 100,
            'source_html' => '',
        ];
        if ($id) {
            $page = $repo->find($id) ?: $page;
        }

        $settings = json_decode((string) ($page['settings_json'] ?? '{}'), true);
        $settings = is_array($settings) ? $settings : [];
        $schema = json_decode((string) ($page['schema_json'] ?? '{}'), true);
        $schema = is_array($schema) ? $schema : [];
        $businessSchema = is_array($schema['local_business'] ?? null) ? $schema['local_business'] : [];
        $formConfig = json_decode((string) ($page['form_config_json'] ?? '{}'), true);
        $formConfig = is_array($formConfig) ? $formConfig : [];
        $ctaConfig = json_decode((string) ($page['cta_config_json'] ?? '{}'), true);
        $ctaConfig = is_array($ctaConfig) ? $ctaConfig : [];
        $advanced = $this->permissions->canManageTechnicalSettings($user);
        $media = $this->mediaOptions();
        $saved = isset($_GET['saved']) ? '<div class="notice">Zmiany zapisane.' . ($page['status']==='published' ? ' Są już widoczne na stronie.' : ' Strona jest szkicem, więc nikt jej jeszcze nie widzi.') . '</div>' : '';
        $errorHtml = $error !== '' ? '<div class="error">' . $this->h($error) . '</div>' : '';
        $liveLink=($id && $page['status']==='published') ? '<a target="_blank" rel="noopener" class="button secondary" href="/'.$this->h(ltrim((string)$page['slug'],'/')).'">Zobacz tę podstronę</a>' : '';
        $action = '/admin/pages/edit' . ($id ? '?id=' . (int) $id : '');
        $preview = '<button type="submit" class="secondary" name="action" value="preview" formtarget="_blank">Podgląd przed zapisaniem</button>';
        $statuses = ['published' => 'Widoczna na stronie', 'draft' => 'Szkic, niewidoczna', 'archived' => 'Archiwum, niewidoczna'];
        $content = '<form method="post" action="' . $action . '" class="page-editor" data-content-form><input type="hidden" name="_studio" value="1">' . Csrf::field()
            . '<div class="editor-columns"><div>'
            . '<label class="field editor-title">Tytuł strony<input name="title" value="' . $this->h($page['title']) . '" required></label>'
            . '<h2>Treść strony</h2><p class="rkv-hint">Strona składa się z części ułożonych od góry do dołu. Kliknij część, żeby zmienić jej tekst lub zdjęcie.</p>'
            . '<div class="page-blocks">' . $this->renderBlockEditor($this->pageBlocksForForm($page), $media, $this->isInternalAdmin($user)) . '</div>'
            . '</div><aside class="editor-side">'
            . '<label class="field">Widoczność<select name="status">' . $this->options($statuses, (string) ($page['status'] ?? 'draft')) . '</select></label>'
            . (($menuEditor=$this->view->editor('menu_editor'))
                ? '<p class="rkv-hint">Stronę dodasz do nawigacji w sekcji <a href="'.$this->h($menuEditor).'">Menu i stopka</a>.</p>'
                : '<label class="field field--switch"><input type="checkbox" name="show_in_menu" value="1"' . (!empty($page['show_in_menu']) ? ' checked' : '') . '> Pokaż w menu strony</label>'
                . '<label class="field">Nazwa w menu<input name="menu_label" value="' . $this->h($page['menu_label'] ?? '') . '" placeholder="taka jak tytuł"></label>')
            . '<label class="field">Adres strony<input name="slug" value="' . $this->h($page['slug']) . '" placeholder="np. o-nas"></label>'
            . $liveLink
            . '</aside></div><div>'
            . ($advanced ? '<details class="panel page-editor__panel"><summary>Ustawienia techniczne (Reklamova)</summary><div class="privacy-settings-grid">'
            . '<label class="field">Szablon<select name="template">' . $this->options(['default' => 'Standard', 'landing' => 'Strona kampanii', 'legal' => 'Dokument prawny', 'wide' => 'Szeroka strona'], (string) ($page['template'] ?? 'default')) . '</select></label>'
            . '<label class="field">Data publikacji<input name="published_at" type="datetime-local" step="1" value="' . $this->h(str_replace(' ','T',$page['published_at'] ?? '')) . '"></label>'
            . '<label class="field">Kolejność<input type="number" name="sort_order" value="' . $this->h($page['sort_order'] ?? 100) . '"></label>'
            . '<label class="field">Pierwszeństwo adresu<input type="number" name="routing_priority" value="' . $this->h($page['routing_priority'] ?? 100) . '"></label>'
            . '<label class="field">Strona nadrzędna<select name="parent_id">' . $this->pageOptions($repo->all(), $page['parent_id'] ?? null, $id) . '</select></label>'
            . '<label class="field field--switch"><input type="checkbox" name="hide_title" value="1"' . (!empty($settings['hide_title']) ? ' checked' : '') . '> Ukryj automatyczny nagłówek strony</label>'
            . '<label class="field">Szerokość strony<select name="layout_width">' . $this->options(['default' => 'Standard', 'wide' => 'Szeroko', 'narrow' => 'Wąsko'], (string) ($settings['layout_width'] ?? 'default')) . '</select></label>'
            . '</div></details><details class="panel page-editor__panel"><summary>Zaawansowany import HTML</summary>'
            . '<label class="field field--wide">Kod HTML starszej strony<textarea name="content" class="code-area">' . $this->h($page['content'] ?? '') . '</textarea></label>'
            . '<label class="field field--wide">Importowany HTML<textarea name="source_html" class="code-area">' . $this->h($page['source_html'] ?? '') . '</textarea></label>'
            . '<label class="field field--switch"><input type="checkbox" name="import_html_as_block" value="1"> Utwórz przejściowy blok HTML z importu</label></details>' : '')
            . '<details class="panel page-editor__panel"><summary>Wygląd w Google i na Facebooku</summary>'
            . '<div class="privacy-settings-grid">'
            . '<label class="field field--wide">Krótki opis strony<textarea name="excerpt">' . $this->h($page['excerpt'] ?? '') . '</textarea></label>'
            . '<label class="field field--half">Tytuł w Google<input name="meta_title" maxlength="190" value="' . $this->h($page['meta_title'] ?? '') . '"></label>'
            . ($advanced ? '<label class="field">Robots<select name="robots">' . $this->options(['index,follow' => 'index, follow', 'noindex,follow' => 'noindex, follow', 'noindex,nofollow' => 'noindex, nofollow'], (string) ($page['robots'] ?? 'index,follow')) . '</select></label>' : '')
            . '<label class="field field--wide">Opis w Google<textarea name="meta_description">' . $this->h($page['meta_description'] ?? '') . '</textarea></label>'
            . ($advanced ? '<label class="field field--half">Canonical URL<input name="canonical_url" value="' . $this->h($page['canonical_url'] ?? '') . '"></label>' : '')
            . '<label class="field field--half">Zdjęcie strony<select name="featured_image">' . $this->mediaSelectOptions($media, (string) ($page['featured_image'] ?? '')) . '</select></label>'
            . ($advanced ? '<label class="field field--half">Open Graph image<select name="og_image">' . $this->mediaSelectOptions($media, (string) (($page['og_image'] ?? '') ?: ($page['featured_image'] ?? ''))) . '</select></label>' : '')
            . '</div><div class="seo-preview"><span>Podgląd wyniku</span><b>' . $this->h((string) (($page['meta_title'] ?? '') ?: ($page['title'] ?? 'Tytuł strony'))) . '</b><p>' . $this->h((string) (($page['meta_description'] ?? '') ?: ($page['excerpt'] ?? 'Opis strony pojawi się tutaj.'))) . '</p></div></details>'
            . ($advanced ? '<details class="panel page-editor__panel"><summary>Zaawansowane dane dla wyszukiwarek</summary>'
            . '<div class="privacy-settings-grid">'
            . '<label class="field field--switch"><input type="checkbox" name="schema_faq_enabled" value="1"' . (!empty($settings['schema_faq_enabled']) ? ' checked' : '') . '> FAQ schema</label>'
            . '<label class="field field--switch"><input type="checkbox" name="schema_breadcrumb_enabled" value="1"' . (!empty($settings['schema_breadcrumb_enabled']) ? ' checked' : '') . '> BreadcrumbList</label>'
            . '<label class="field field--switch"><input type="checkbox" name="schema_local_business_enabled" value="1"' . (!empty($settings['schema_local_business_enabled']) ? ' checked' : '') . '> LocalBusiness</label>'
            . '<label class="field field--half">Nazwa firmy<input name="schema_business_name" value="' . $this->h($businessSchema['name'] ?? '') . '"></label>'
            . '<label class="field field--half">Telefon<input name="schema_business_phone" value="' . $this->h($businessSchema['phone'] ?? '') . '"></label>'
            . '<label class="field field--half">E-mail<input name="schema_business_email" value="' . $this->h($businessSchema['email'] ?? '') . '"></label>'
            . '<label class="field field--wide">Adres<textarea name="schema_business_address">' . $this->h($businessSchema['address'] ?? '') . '</textarea></label>'
            . '<label class="field field--wide">Własny JSON-LD<textarea name="schema_custom_jsonld" class="code-area">' . $this->h($schema['custom_jsonld'] ?? '') . '</textarea></label>'
            . '</div></details>' : '')
            . '<details class="panel page-editor__panel"><summary>Formularz lub przycisk na końcu strony</summary>'
            . '<div class="privacy-settings-grid">'
            . '<label class="field field--switch"><input type="checkbox" name="page_form_enabled" value="1"' . (!empty($formConfig['enabled']) ? ' checked' : '') . '> Formularz na tej stronie</label>'
            . '<label class="field">Typ formularza<select name="page_form_type">' . $this->options(['contact' => 'Kontakt', 'offer' => 'Zapytanie ofertowe', 'newsletter' => 'Newsletter', 'order' => 'Zamówienie'], (string) ($formConfig['type'] ?? 'contact')) . '</select></label>'
            . '<label class="field field--half">Tytuł formularza<input name="page_form_title" value="' . $this->h($formConfig['title'] ?? '') . '"></label>'
            . '<label class="field field--half">E-mail odbiorcy<input name="page_form_target_email" value="' . $this->h($formConfig['target_email'] ?? '') . '"></label>'
            . '<label class="field field--switch"><input type="checkbox" name="page_form_marketing_consent" value="1"' . (!empty($formConfig['marketing_consent']) ? ' checked' : '') . '> Pole zgody marketingowej</label>'
            . '<label class="field field--switch"><input type="checkbox" name="page_cta_enabled" value="1"' . (!empty($ctaConfig['enabled']) ? ' checked' : '') . '> Zachęta do kontaktu na końcu strony</label>'
            . '<label class="field">Wygląd przycisku<select name="page_cta_variant">' . $this->options(['standard' => 'Standard', 'soft' => 'Jasny', 'dark' => 'Ciemny'], (string) ($ctaConfig['variant'] ?? 'standard')) . '</select></label>'
            . '<label class="field field--half">Nagłówek zachęty<input name="page_cta_title" value="' . $this->h($ctaConfig['title'] ?? '') . '"></label>'
            . '<label class="field field--half">Tekst przycisku<input name="page_cta_button_label" value="' . $this->h($ctaConfig['button_label'] ?? '') . '"></label>'
            . '<label class="field field--half">Adres przycisku<input name="page_cta_button_url" value="' . $this->h($ctaConfig['button_url'] ?? '') . '"></label>'
            . '<label class="field field--wide">Tekst zachęty<textarea name="page_cta_text">' . $this->h($ctaConfig['text'] ?? '') . '</textarea></label>'
            . '</div></details></div>'
            . '<input type="hidden" name="_complete" value="1"><div class="sticky-save">' . $preview . '<button>Zapisz zmiany</button></div>'
            . '</form>';

        $privacyUrl = '/' . trim((string) ($page['slug'] ?? ''), '/');
        $privacyPanel = !$advanced ? '' : '<section class="panel"><h2>Skrypty / Prywatność</h2><p>Sprawdź lub dodaj skrypty prywatnościowe przypisane tylko do tej podstrony. Skrypty analityczne i marketingowe pozostaną blokowane do czasu zgody użytkownika.</p>'
            . '<a class="button secondary" href="/admin/privacy/scripts?url=' . rawurlencode($privacyUrl) . '">Zobacz skrypty dla podstrony</a> '
            . '<a class="button secondary" href="/admin/privacy/scripts/edit?url=' . rawurlencode($privacyUrl) . '">Dodaj skrypt do tej podstrony</a></section>';

        $revisions = '';
        if ($id) {
            foreach ($repo->revisions($id) as $revision) {
                $revisions .= '<tr><td>v' . (int) $revision['version_number'] . '</td><td>' . $this->h($revision['title'] ?? '') . '</td><td>' . $this->h($revision['created_at'] ?? '') . '</td><td><form method="post" action="/admin/pages/edit?id=' . (int) $id . '" onsubmit="return confirm(\'Przywrócić tę wersję?\')">' . Csrf::field() . '<input type="hidden" name="action" value="restore_revision"><input type="hidden" name="revision_id" value="' . (int) $revision['id'] . '"><button class="secondary">Przywróć</button></form></td></tr>';
            }
            $privacyPanel .= '<details class="panel"><summary>Poprzednie wersje strony</summary><table><thead><tr><th>Wersja</th><th>Tytuł</th><th>Data</th><th></th></tr></thead><tbody>' . ($revisions ?: '<tr><td colspan="4">Historia pojawi się po pierwszej zmianie strony.</td></tr>') . '</tbody></table></details>';
        }


        $this->view->render($id ? 'Edytuj stronę' : 'Nowa strona', $saved . $errorHtml . $content . $privacyPanel, $user);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed>|null $beforePage
     */
    private function preserveRestrictedPageFields(array &$data, ?array $beforePage, array $user): void
    {
        if ($this->view->editor('menu_editor')) {
            $data['show_in_menu']=$beforePage['show_in_menu'] ?? 0;
            $data['menu_label']=$beforePage['menu_label'] ?? '';
        }
        if (!$this->permissions->canManageTechnicalSettings($user)) {
            $data['content'] = $beforePage['content'] ?? '';
            $data['source_html'] = $beforePage['source_html'] ?? '';
            unset($data['import_html_as_block'],$data['blocks_json']);
            $oldBlocks=json_decode((string)($beforePage['blocks_json'] ?? ''),true) ?: [];
            foreach ($data['block_type'] ?? [] as $i=>$type) {
                $idx=(int)($data['block_original'][$i] ?? -1);
                $old=$oldBlocks[$idx] ?? [];
                $data['block_html'][$i]=$old['html'] ?? '';
                if ($type==='html' && ($old['type'] ?? '')!=='html') { $data['block_type'][$i]=''; }
                $data['block_schema_enabled'][$i]=$old['schema_enabled'] ?? false;
            }
        }
        if (!$this->permissions->canManageTechnicalSettings($user)) {
            foreach (['template','published_at','sort_order','routing_priority','parent_id','settings_json','source_html','hide_title','layout_width','schema_faq_enabled','schema_breadcrumb_enabled','schema_local_business_enabled'] as $name) {
                unset($data[$name]);
            }
        }
        if (!$this->permissions->canManageTechnicalSettings($user)) {
            foreach (array_keys($data) as $name) {
                if (str_starts_with((string)$name, 'schema_')) { unset($data[$name]); }
            }
            foreach (['canonical_url','robots','og_image','schema_json','custom_schema_json','schema_type'] as $name) { unset($data[$name]); }
        }
        if (!$beforePage) { return; }

        if (!$this->permissions->canManageTechnicalSettings($user)) {
            foreach (['template', 'published_at', 'sort_order', 'routing_priority', 'parent_id', 'settings_json', 'source_html'] as $field) {
                if (array_key_exists($field, $beforePage)) {
                    $data[$field] = $beforePage[$field];
                }
            }
        }

        if (!$this->permissions->canManageTechnicalSettings($user)) {
            foreach (['canonical_url', 'robots', 'og_image', 'schema_json'] as $field) {
                if (array_key_exists($field, $beforePage)) {
                    $data[$field] = $beforePage[$field];
                }
            }
        }
    }

    private function previewPage(array $user, ?array $draft=null): void
    {
        $id = isset($_GET['id']) ? (int) $_GET['id'] : 0;
        header('Cache-Control: private, no-store');
        header('X-Robots-Tag: noindex, nofollow');
        header("Content-Security-Policy: default-src 'self'; img-src 'self' https:; style-src 'self' 'unsafe-inline'; script-src 'none'; form-action 'none'; frame-src 'none'; base-uri 'none'");
        $page = $draft ?? (new PageRepository($this->pdo))->find($id);
        if (!$page) {
            http_response_code(404);
            echo 'Nie znaleziono strony.';
            return;
        }

        $themePreview = $this->view->editor('page_preview');
        if (is_callable($themePreview)) {
            $themePreview($page);
            return;
        }
        $config = new Config($this->container);
        $siteName = (string) $config->get('app', 'name', 'Reklamova CMS');
        $renderer = new PageRenderer();
        $meta = $renderer->meta($page, $siteName, (string) $config->get('app', 'url', ''));

        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><html lang="pl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>Podgląd - ' . $this->h($meta['title']) . '</title><link rel="stylesheet" href="/assets/core/page.css">'
            . (string) ($meta['schema'] ?? '')
            . '<style>.preview-bar{position:sticky;top:0;z-index:20;display:flex;justify-content:space-between;gap:16px;align-items:center;padding:12px 22px;background:#090b18;color:#fff;font-family:Geologica,system-ui,sans-serif}.preview-bar a{color:#ffd34b;text-decoration:none;font-weight:700}</style>'
            . '</head><body class="cms-public"><div class="preview-bar"><span>Podgląd roboczy: ' . $this->h($page['title'] ?? '') . '</span><a href="/admin/pages/edit?id=' . (int) $id . '">Wróć do edycji</a></div>'
            . $renderer->render($page)
            . '</body></html>';
    }

    private function h(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }

    /**
     * @param array<string, string> $items
     */
    private function options(array $items, string $selected): string
    {
        $html = '';
        foreach ($items as $value => $label) {
            $html .= '<option value="' . $this->h($value) . '"' . ($value === $selected ? ' selected' : '') . '>' . $this->h($label) . '</option>';
        }

        return $html;
    }

    /**
     * @param array<int, array<string, mixed>> $pages
     */
    private function pageOptions(array $pages, mixed $selected, ?int $currentId): string
    {
        $html = '<option value="">Brak</option>';
        foreach ($pages as $page) {
            if ($currentId !== null && (int) $page['id'] === $currentId) {
                continue;
            }
            $html .= '<option value="' . (int) $page['id'] . '"' . ((int) $selected === (int) $page['id'] ? ' selected' : '') . '>' . $this->h($page['title'] ?? '') . '</option>';
        }

        return $html;
    }

    private function statusPill(string $status): string
    {
        $labels = [
            'published' => 'Widoczna',
            'draft' => 'Szkic',
            'archived' => 'Archiwum',
        ];

        return '<span class="status-pill status-pill--' . $this->h($status) . '">' . $this->h($labels[$status] ?? $status) . '</span>';
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function pageBlocksForForm(array $page): array
    {
        $blocks = json_decode((string) ($page['blocks_json'] ?? ''), true);
        $blocks = is_array($blocks) ? array_values(array_filter($blocks, 'is_array')) : [];
        while (count($blocks) < 1) {
            $blocks[] = ['type' => '', 'title' => '', 'text' => '', 'media_url' => '', 'button_label' => '', 'button_url' => '', 'items' => [], 'gallery' => [], 'html' => ''];
        }

        return $blocks;
    }

    /**
     * @param array<int, array<string, mixed>> $blocks
     */
    private function renderBlockEditor(array $blocks, array $media, bool $advanced): string
    {
        $html = '';
        $typeLabels = [
            '' => 'Dodaj sekcję',
            'hero' => 'Główny baner',
            'text' => 'Tekst',
            'image_text' => 'Zdjęcie i tekst',
            'cards' => 'Kafelki, np. usługi',
            'faq' => 'Najczęstsze pytania',
            'cta' => 'Zachęta do kontaktu',
            'gallery' => 'Galeria',
            'map' => 'Mapa',
            'form' => 'Formularz',
            'html' => 'Zaimportowany kod HTML',
        ];

        foreach ($blocks as $index => $block) {
            $type = (string) ($block['type'] ?? '');
            $options = $typeLabels;
            if (!$advanced) {
                unset($options['html']);
                if ($type==='html') { $options['html']='Zachowana treść strony'; }
            }
            $gallery = is_array($block['gallery'] ?? null) ? array_values($block['gallery']) : [];
            $open = count($blocks) === 1 ? ' open' : '';
            $summaryTitle = $options[$type] ?? 'Sekcja ' . ($index + 1);
            $summaryHint = $type === '' ? 'Pusta część nie pokaże się na stronie.' : '';
            $html .= '<details class="page-block-editor"' . $open . '><summary><b>Sekcja ' . ($index + 1) . ': ' . $this->h($summaryTitle) . '</b><span>' . $this->h($summaryHint) . '</span></summary>'
                . '<div class="privacy-settings-grid">'
                . '<input type="hidden" name="block_original[]" value="' . $index . '"><textarea hidden name="block_rich[]">' . $this->h(\Reklamova\Cms\Pages\RichText::clean((string)($block['rich'] ?? ''))) . '</textarea><label class="field field--half">Typ sekcji<select name="block_type[]">' . $this->options($options, $type) . '</select></label>'
                . '<label class="field field--half">Nagłówek<input name="block_title[]" value="' . $this->h($block['title'] ?? '') . '"></label>'
                . '<label class="field field--half">Zdjęcie<select name="block_media_url[]">' . $this->mediaSelectOptions($media, (string) ($block['media_url'] ?? '')) . '</select></label>'
                . '<label class="field field--wide">Tekst<textarea name="block_text[]">' . $this->h($block['text'] ?? '') . '</textarea></label>'
                . '<label class="field field--half">Tekst przycisku<input name="block_button_label[]" value="' . $this->h($block['button_label'] ?? '') . '"></label>'
                . '<label class="field field--half">Adres odnośnika<input name="block_button_url[]" value="' . $this->h($block['button_url'] ?? '') . '"></label>'
                . '<label class="field">Typ formularza<select name="block_form_type[]">' . $this->options(['contact' => 'Kontakt', 'offer' => 'Zapytanie ofertowe', 'newsletter' => 'Newsletter', 'order' => 'Zamówienie'], (string) ($block['form_type'] ?? 'contact')) . '</select></label>'
                . '<label class="field">Wygląd przycisku<select name="block_cta_variant[]">' . $this->options(['standard' => 'Standard', 'soft' => 'Jasny', 'dark' => 'Ciemny'], (string) ($block['cta_variant'] ?? 'standard')) . '</select></label>'
                . '<label class="field field--half">Adres mapy<input name="block_map_address[]" value="' . $this->h($block['map_address'] ?? '') . '"></label>'
                . '<label class="field field--half">Adres osadzonej mapy<input name="block_map_embed_url[]" value="' . $this->h($block['map_embed_url'] ?? '') . '"></label>'
                . ($advanced ? '<details class="field--wide" data-section-advanced><summary>Ustawienia zaawansowane sekcji</summary><label class="field field--switch"><input type="checkbox" name="block_schema_enabled[' . $index . ']" value="1"' . (!empty($block['schema_enabled']) ? ' checked' : '') . '> Dane strukturalne dla tej sekcji</label></details>' : '')
                . '<label class="field field--wide">Karty lub pytania<textarea name="block_items[]" placeholder="Karty: Tytuł | opis | /link&#10;FAQ: Pytanie | odpowiedź">' . $this->h($this->blockItemsText($block)) . '</textarea></label>'
                . '<label class="field field--wide">Zdjęcia galerii<textarea name="block_gallery[]" data-gallery>' . $this->h(implode("\n",array_column($gallery,'url'))) . '</textarea></label>'
                . ($advanced ? '<label class="field field--wide">HTML tej sekcji<textarea name="block_html[]" class="code-area">' . $this->h($block['html'] ?? '') . '</textarea></label>' : '')
                . '</div></details>';
        }

        return $html;
    }

    /**
     * @return array<int, array{filename:string,path:string}>
     */
    private function mediaOptions(): array
    {
        if (!$this->tableExists('cms_media')) {
            return [];
        }

        try {
            $rows = $this->pdo->query('SELECT filename, path FROM cms_media WHERE mime_type LIKE "image/%" ORDER BY created_at DESC, id DESC LIMIT 200')->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable) {
            return [];
        }

        return array_map(static fn (array $row): array => [
            'filename' => (string) ($row['filename'] ?? ''),
            'path' => (string) ($row['path'] ?? ''),
        ], $rows ?: []);
    }

    private function mediaSelectOptions(array $media, string $selected): string
    {
        $html = '<option value="">Brak</option>';
        foreach ($media as $item) {
            $path = (string) ($item['path'] ?? '');
            if ($path === '') {
                continue;
            }
            $label = (string) (($item['filename'] ?? '') ?: $path);
            $html .= '<option value="' . $this->h($path) . '"' . ($path === $selected ? ' selected' : '') . '>' . $this->h($label) . '</option>';
        }

        if ($selected !== '' && !array_filter($media, static fn (array $item): bool => (string) ($item['path'] ?? '') === $selected)) {
            $html .= '<option value="' . $this->h($selected) . '" selected>' . $this->h($selected) . '</option>';
        }

        return $html;
    }

    private function gallerySelect(array $media, int $index, string $selected): string
    {
        return '<select name="block_gallery_media_' . $index . '[]">' . $this->mediaSelectOptions($media, $selected) . '</select>';
    }

    private function blockItemsText(array $block): string
    {
        $type = (string) ($block['type'] ?? '');
        $lines = [];
        foreach (($block['items'] ?? []) as $item) {
            if (!is_array($item)) {
                continue;
            }
            if ($type === 'faq') {
                $lines[] = (string) ($item['question'] ?? '') . ' | ' . (string) ($item['answer'] ?? '');
                continue;
            }
            $lines[] = (string) ($item['title'] ?? '') . ' | ' . (string) ($item['text'] ?? '') . ' | ' . (string) ($item['url'] ?? '');
        }

        return implode("\n", $lines);
    }

    /** Some hosts run the web site and the console on different PHP versions. */
    private static function uploadLimitBytes(string $value): int
    {
        if (function_exists('ini_parse_quantity')) {
            return max(0, ini_parse_quantity($value));
        }
        if (!preg_match('/^(\d+)\s*([KMG]?)$/iD', trim($value), $m)) {
            return 0;
        }
        $factor = match (strtoupper($m[2])) {
            'K' => 1024,
            'M' => 1048576,
            'G' => 1073741824,
            default => 1,
        };
        return (int) min(PHP_INT_MAX, (int) $m[1] * $factor);
    }

    private function media(array $user): void
    {
        $config = new Config($this->container);
        $limit = (int)$config->get('app','media_max_upload_bytes',class_exists(\Reklamova\Cms\Media\MediaUploadPolicy::class) ? 25*1024*1024 : 10*1024*1024);
        foreach (['upload_max_filesize','post_max_size'] as $setting) {
            $bound=self::uploadLimitBytes((string)ini_get($setting));
            if ($bound>0) { $limit=min($limit,$bound); }
        }
        (new MediaLibrary($this->pdo,$this->container['public_path'],$this->view,$this->activity,$limit))->screen($user);
    }

    private function settings(array $user): void
    {
        if (($contact = $this->view->editor('contact')) && $this->editorial->allowed($contact)) {
            Url::redirect($contact);
        }
        $config = new Config($this->container);
        $content = '<section class="panel system-hero"><div><span class="eyebrow">Ustawienia</span><h2>Podstawowe dane strony</h2><p>Tu pokazujemy tylko informacje potrzebne do codziennej obsługi strony.</p></div></section>'
            . '<section class="panel"><p><b>Nazwa strony:</b> ' . htmlspecialchars($config->get('app', 'client_name', $config->get('app','name','Reklamova CMS')), ENT_QUOTES) . '</p>'
            . '<p><b>Adres strony:</b> ' . htmlspecialchars($config->get('app', 'url', ''), ENT_QUOTES) . '</p>'
            . ($this->isInternalAdmin($user) ? '<p><b>Motyw strony:</b> ' . htmlspecialchars($config->get('app', 'active_theme', 'client-default'), ENT_QUOTES) . '</p>' : '')
            . '</section>';

        $this->view->render('Ustawienia strony', $content, $user);
    }

    private function account(array $user): void
    {
        $notice = null;
        $error = null;

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            if (!Csrf::verify($_POST['_csrf'] ?? null)) {
                $error = 'Sesja formularza wygasła. Spróbuj ponownie.';
            } else {
                $currentPassword = (string) ($_POST['current_password'] ?? '');
                $newPassword = (string) ($_POST['new_password'] ?? '');
                $repeatPassword = (string) ($_POST['repeat_password'] ?? '');

                if (strlen($newPassword) < 12) {
                    $error = 'Nowe hasło musi mieć co najmniej 12 znaków.';
                } elseif ($newPassword !== $repeatPassword) {
                    $error = 'Powtórzone hasło nie jest takie samo.';
                } elseif (!$this->auth->changePassword((int) $user['id'], $currentPassword, $newPassword)) {
                    $error = 'Obecne hasło jest nieprawidłowe.';
                } else {
                    $notice = 'Hasło zostało zmienione.';
                    $this->logSecurityEvent('admin_password_changed', (int) $user['id'], (string) $user['email']);
                }
            }
        }

        $content = '<section class="panel account-panel">'
            . '<h2>Dane konta</h2>'
            . '<p><b>Użytkownik:</b> ' . htmlspecialchars((string) ($user['name'] ?: $user['email']), ENT_QUOTES) . '<br><b>E-mail:</b> ' . htmlspecialchars((string) $user['email'], ENT_QUOTES) . '</p>'
            . '</section>'
            . '<section class="panel account-panel"><h2>Zmień hasło</h2>'
            . ($notice ? '<div class="notice">' . htmlspecialchars($notice, ENT_QUOTES) . '</div>' : '')
            . ($error ? '<div class="error">' . htmlspecialchars($error, ENT_QUOTES) . '</div>' : '')
            . '<form method="post" class="settings-form">' . Csrf::field()
            . '<label>Obecne hasło<input type="password" name="current_password" autocomplete="current-password" required></label>'
            . '<label>Nowe hasło<input type="password" name="new_password" autocomplete="new-password" minlength="12" required></label>'
            . '<label>Powtórz nowe hasło<input type="password" name="repeat_password" autocomplete="new-password" minlength="12" required></label>'
            . '<button>Zmień hasło</button></form></section>';

        $this->view->render('Konto', $content, $user);
    }

    private function modules(array $user): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            if (!Csrf::verify($_POST['_csrf'] ?? null)) {
                $this->view->render('Moduły strony', '<section class="panel error-panel"><h2>Sesja wygasła</h2><p>Odśwież stronę i spróbuj ponownie.</p></section>', $user);
                return;
            }

            try {
                $moduleSlug = (string) ($_POST['slug'] ?? '');
                $moduleEnabled = ($_POST['action'] ?? '') === 'enable';
                $this->modules->setEnabled($this->pdo, $moduleSlug, $moduleEnabled);
                $this->activity->log($user, $moduleEnabled ? 'module.enabled' : 'module.disabled', 'module', null, null, ['slug' => $moduleSlug]);
                Url::redirect('/admin/modules?saved=1');
            } catch (\Throwable $exception) {
                $this->view->render('Moduły strony', '<section class="panel error-panel"><h2>Nie można zmienić modułu</h2><p>' . $this->h($exception->getMessage()) . '</p></section>', $user);
                return;
            }
        }

        $rows = '';
        foreach ($this->modules->modulesWithState($this->pdo) as $module) {
            $slug = (string) ($module['slug'] ?? '');
            $enabled = !empty($module['enabled']);
            $locked = !empty($module['locked']);
            $button = $locked
                ? '<span class="pill">Systemowa</span>'
                : '<form method="post" onsubmit="return confirm(\'Zmienić status tej funkcji?\')">' . Csrf::field() . '<input type="hidden" name="slug" value="' . $this->h($slug) . '"><button class="secondary" name="action" value="' . ($enabled ? 'disable' : 'enable') . '">' . ($enabled ? 'Wyłącz' : 'Włącz') . '</button></form>';
            $rows .= '<tr><td><b>' . $this->h($module['name'] ?? $slug) . '</b><br><small>' . $this->h($slug) . '</small></td>'
                . '<td>' . ($enabled ? '<span class="pill success">Aktywna</span>' : '<span class="pill">Nieaktywna</span>') . '</td>'
                . '<td>' . $this->h($module['source'] ?? 'official') . '</td>'
                . '<td>' . $this->h($module['version'] ?? '-') . '</td>'
                . '<td>' . (!empty($module['visible_in_client_nav']) ? 'Tak' : 'Nie') . '</td>'
                . '<td>' . (!empty($module['client_manageable']) ? 'Tak' : 'Nie') . '</td>'
                . '<td>' . $button . '</td></tr>';
        }

        $content = '<section class="panel system-hero"><div><span class="eyebrow">Reklamova</span><h2>Moduły strony</h2><p>Włączaj tylko te moduły, których dana strona faktycznie używa. Moduły systemowe pozostają zablokowane, żeby nie uszkodzić instalacji.</p></div></section>'
            . '<section class="panel"><table><thead><tr><th>Moduł</th><th>Status</th><th>Typ</th><th>Wersja</th><th>Menu klienta</th><th>Klient zarządza</th><th></th></tr></thead><tbody>' . ($rows ?: '<tr><td colspan="7">Brak modułów do pokazania.</td></tr>') . '</tbody></table></section>';
        $this->view->render('Moduły strony', $content, $user);
    }

    private function installations(array $user): void
    {
        $service = new CentralInstallationsService($this->container);
        $installations = $service->installations();

        $rows = '';
        foreach ($installations as $installation) {
            $siteId = (string) ($installation['site_id'] ?? '');
            $domain = (string) ($installation['domain'] ?? '');
            $activeModules = is_array($installation['active_modules'] ?? null) ? $installation['active_modules'] : [];
            $policy = is_array($installation['module_policy'] ?? null) ? $installation['module_policy'] : [];
            $lastUpdate = is_array($installation['last_update'] ?? null) ? $installation['last_update'] : null;
            $updateLabel = !empty($installation['update_available']) ? '<span class="pill warning">Jest aktualizacja</span>' : '<span class="pill success">Aktualna</span>';
            $license = (string) ($installation['license_status'] ?? 'active');
            $licenseLabel = $license === 'active' ? '<span class="pill success">Aktywna</span>' : '<span class="pill">' . $this->h($license) . '</span>';
            $panelUrl = $domain !== '' ? 'https://' . $domain . '/admin' : '';

            $rows .= '<tr>'
                . '<td><b>' . $this->h($domain !== '' ? $domain : $siteId) . '</b><br><small>' . $this->h($siteId) . '</small></td>'
                . '<td>' . $this->h($installation['current_version'] ?? '') . '</td>'
                . '<td>' . $this->h($installation['latest_version'] ?? '') . '</td>'
                . '<td>' . $updateLabel . '</td>'
                . '<td>' . $licenseLabel . '<br><small>' . $this->h($installation['channel'] ?? 'stable') . '</small></td>'
                . '<td>' . $this->h($installation['php_version'] ?: 'brak danych') . '</td>'
                . '<td>' . $this->moduleSummary($activeModules) . '</td>'
                . '<td>' . ($policy ? '<span class="pill success">Ustawiona</span><br><small>' . $this->h($policy['updated_at'] ?? '') . '</small>' : '<span class="pill">Brak polityki</span>') . '</td>'
                . '<td>' . $this->h($installation['checked_at'] ?: 'brak checku') . ($lastUpdate ? '<br><small>' . $this->h($lastUpdate['event'] ?? '') . ' ' . $this->h($lastUpdate['created_at'] ?? '') . '</small>' : '') . '</td>'
                . '<td><div class="actions"><a class="button secondary" href="/admin/installations/modules?site_id=' . rawurlencode($siteId !== '' ? $siteId : $domain) . '">Moduły</a>'
                . ($panelUrl !== '' ? '<a class="button secondary" href="' . $this->h($panelUrl) . '" target="_blank" rel="noopener">Panel</a>' : '')
                . '</div></td>'
                . '</tr>';
        }

        $content = '<section class="panel system-hero"><div><span class="eyebrow">Reklamova Central</span><h2>Instalacje CMS</h2><p>To jest lista stron podpiętych do centralnego update servera. Tutaj widzisz wersje, licencje, ostatni kontakt z serwerem i politykę modułów dla konkretnej instalacji.</p></div><a class="button secondary" href="/admin/modules">Moduły tej instalacji</a></section>'
            . '<section class="panel central-note"><h2>Jak to działa</h2><p>Instalacje klientów cyklicznie odpytują updates.reklamova.pl. Panel centralny zapisuje politykę modułów w update serverze, a instalacja stosuje ją przy najbliższym checku lub aktualizacji. Motywy, uploady i konfiguracje klientów dalej są chronione.</p></section>'
            . '<section class="panel"><table class="installations-table"><thead><tr><th>Instalacja</th><th>CMS</th><th>Najnowsza</th><th>Status</th><th>Licencja</th><th>PHP</th><th>Moduły aktywne</th><th>Polityka</th><th>Ostatni kontakt</th><th></th></tr></thead><tbody>'
            . ($rows ?: '<tr><td colspan="10">Nie ma jeszcze instalacji w rejestrze update servera albo brakuje konfiguracji <code>central_update_server_token</code>.</td></tr>')
            . '</tbody></table></section>';

        $this->view->render('Instalacje CMS', $content, $user);
    }

    private function installationModules(array $user): void
    {
        $siteId = trim((string) ($_GET['site_id'] ?? $_POST['site_id'] ?? ''));
        $service = new CentralInstallationsService($this->container);
        $installation = $siteId !== '' ? $service->installation($siteId) : null;
        if (!$installation) {
            $this->view->render('Moduły instalacji', '<section class="panel error-panel"><h2>Nie znaleziono instalacji</h2><p>Wróć do listy i wybierz stronę z rejestru update servera.</p><a class="button secondary" href="/admin/installations">Lista instalacji</a></section>', $user);
            return;
        }

        $available = array_filter(
            $this->modules->discover(),
            static fn (array $module): bool => (string) ($module['source'] ?? 'official') !== 'custom'
        );
        uasort($available, static fn (array $a, array $b): int => ((int) ($a['sort_order'] ?? 500)) <=> ((int) ($b['sort_order'] ?? 500)));

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            if (!Csrf::verify($_POST['_csrf'] ?? null)) {
                $this->view->render('Moduły instalacji', '<section class="panel error-panel"><h2>Sesja wygasła</h2><p>Odśwież stronę i spróbuj ponownie.</p></section>', $user);
                return;
            }

            $policyModules = [];
            foreach ($available as $slug => $module) {
                if (!empty($module['locked'])) {
                    continue;
                }
                $policyModules[(string) $slug] = isset($_POST['modules'][(string) $slug]);
            }
            $service->saveModulePolicy($siteId, $policyModules, $user);
            $this->activity->log($user, 'central.module_policy.updated', 'installation', null, null, ['site_id' => $siteId, 'modules' => $policyModules]);
            Url::redirect('/admin/installations/modules?site_id=' . rawurlencode($siteId) . '&saved=1');
        }

        $policy = $service->modulePolicy($siteId);
        $policyModules = is_array($policy['modules'] ?? null) ? $policy['modules'] : [];
        $activeModules = is_array($installation['active_modules'] ?? null) ? $installation['active_modules'] : [];
        $saved = isset($_GET['saved']) ? '<div class="notice">Polityka modułów została zapisana. Instalacja zastosuje ją po najbliższym checku update servera albo po wejściu w aktualizacje CMS.</div>' : '';
        $rows = '';
        foreach ($available as $slug => $module) {
            $locked = !empty($module['locked']);
            $currentActive = array_key_exists((string) $slug, $activeModules);
            $enabled = array_key_exists((string) $slug, $policyModules) ? (bool) $policyModules[(string) $slug] : $currentActive;
            $checkbox = $locked
                ? '<span class="pill">Systemowy</span>'
                : '<label class="module-toggle"><input type="checkbox" name="modules[' . $this->h($slug) . ']" value="1"' . ($enabled ? ' checked' : '') . '> Aktywny</label>';
            $rows .= '<tr>'
                . '<td><b>' . $this->h($module['menu_label'] ?? $module['name'] ?? $slug) . '</b><br><small>' . $this->h($module['description'] ?? '') . '</small></td>'
                . '<td><code>' . $this->h($slug) . '</code></td>'
                . '<td>' . $this->h($module['source'] ?? 'core') . '</td>'
                . '<td>' . ($currentActive ? '<span class="pill success">Aktywny teraz</span>' : '<span class="pill">Nieaktywny teraz</span>') . '</td>'
                . '<td>' . (!empty($module['visible_in_client_nav']) ? 'Tak' : 'Nie') . '</td>'
                . '<td>' . $checkbox . '</td>'
                . '</tr>';
        }

        $content = '<section class="panel system-hero system-hero--titled"><div><h2>' . $this->h($installation['domain'] ?: $installation['site_id']) . '</h2><p>Ustaw tutaj, które oficjalne moduły core mają być aktywne na tej instalacji. Moduły systemowe są chronione, a moduły custom klienta nie są nadpisywane przez core.</p></div><a class="button secondary" href="/admin/installations">Wróć do instalacji</a></section>'
            . $saved
            . '<section class="panel central-note"><h2>Aktualny raport instalacji</h2><p><b>CMS:</b> ' . $this->h($installation['current_version'] ?? '') . ' / <b>PHP:</b> ' . $this->h($installation['php_version'] ?: 'brak danych') . ' / <b>Ostatni check:</b> ' . $this->h($installation['checked_at'] ?: 'brak danych') . '</p><p><b>Aktywne moduły zgłoszone przez instalację:</b> ' . $this->moduleSummary($activeModules) . '</p></section>'
            . '<form method="post" class="panel">' . Csrf::field() . '<input type="hidden" name="site_id" value="' . $this->h($siteId) . '">'
            . '<table class="installations-table"><thead><tr><th>Moduł</th><th>Slug</th><th>Typ</th><th>Status lokalny</th><th>Menu klienta</th><th>Polityka centralna</th></tr></thead><tbody>' . $rows . '</tbody></table>'
            . '<div class="actions form-actions"><button>Zapisz politykę modułów</button><a class="button secondary" href="/admin/installations">Anuluj</a></div></form>';

        $this->view->render('Moduły instalacji', $content, $user);
    }

    private function themes(array $user): void
    {
        $themes = (new ThemeManager($this->container))->discover();
        $body = '';
        foreach ($themes as $theme) {
            $body .= '<tr><td>' . htmlspecialchars($theme['name'] ?? $theme['slug'], ENT_QUOTES) . '</td><td>' . htmlspecialchars($theme['slug'], ENT_QUOTES) . '</td><td>' . htmlspecialchars($theme['version'] ?? '-', ENT_QUOTES) . '</td><td>' . htmlspecialchars($theme['type'] ?? '-', ENT_QUOTES) . '</td></tr>';
        }

        $this->view->render('Motyw', '<table><thead><tr><th>Nazwa</th><th>Slug</th><th>Wersja</th><th>Typ</th></tr></thead><tbody>' . $body . '</tbody></table>', $user);
    }

    private function updates(array $user): void
    {
        $this->system($user);
    }

    private function system(array $user): void
    {
        $client = new UpdateClient($this->container);
        $status = $client->localStatus();
        $result = null;
        $error = null;
        $canManageUpdates = $this->permissions->can($user, 'manage_updates');

        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && !$canManageUpdates) {
            $error = 'Aktualizacje CMS wykonuje Reklamova.';
        } elseif (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && Csrf::verify($_POST['_csrf'] ?? null)) {
            $action = (string) ($_POST['action'] ?? 'check');
            try {
                $health = (new HealthCheck($this->container))->run();
                $modules = $this->activeModuleVersions();
                $check = $client->check($health, $modules);
                $result = ['check' => $check];
                $policy = $check['body']['module_policy'] ?? null;
                if (is_array($policy) && !empty($policy['modules']) && is_array($policy['modules'])) {
                    $result['module_policy'] = $this->modules->applyCentralPolicy($this->pdo, $policy);
                    (new Migrator($this->container))->runActiveModuleMigrations();
                }

                if ($action === 'dry_run') {
                    $result['dry_run'] = (new UpdateRunner($this->container, $client))->dryRun($check);
                }

                if ($action === 'apply') {
                    $package = $check['body']['package'] ?? null;
                    $apply = (new UpdateRunner($this->container, $client))->apply($check);
                    $this->activity->log($user, 'cms.updated', 'update', null, ['version' => $this->container['cms_version']], ['package' => $package, 'result' => $apply]);
                    $result['apply'] = $apply;
                    $redirectPath = $this->permissions->can($user, 'manage_updates') ? '/admin/system?updated=1' : '/admin/updates?updated=1';
                    Url::redirect($redirectPath);
                }
            } catch (\Throwable $exception) {
                $error = $exception->getMessage();
            }
        }

        $health = (new HealthCheck($this->container))->run();
        $cached = $client->cachedStatus() ?: [];
        $updateBody = $result['check']['body'] ?? $cached['result']['body'] ?? [];
        $currentVersion = (string) $status['cms_version'];
        $latestVersion = (string) ($updateBody['latest_version'] ?? $currentVersion);
        $updateAvailable = !empty($updateBody['update_available']) && version_compare($latestVersion, $currentVersion, '>');
        $checkState = $updateAvailable ? 'Dostępna jest wersja ' . $latestVersion : 'CMS jest aktualny';
        $backupStatus = !empty($health['writable_paths']['app/storage']) ? 'Kopia bezpieczeństwa gotowa' : 'Wymaga pomocy Reklamova';
        $connectionStatus = !empty($cached['result']['status']) && (int) $cached['result']['status'] === 200 ? 'Połączono z serwerem aktualizacji' : 'Gotowe do sprawdzenia';
        $lastCheckedAt = (string) ($cached['checked_at'] ?? 'Jeszcze nie sprawdzano');

        $updatedNotice = isset($_GET['updated']) ? '<section class="panel notice-panel"><h2>Aktualizacja zakończona</h2><p>CMS został zaktualizowany i panel został automatycznie odświeżony.</p></section>' : '';

        $content = $updatedNotice . '<section class="panel system-hero update-hero"><div><span class="eyebrow">Aktualizacje CMS</span><h2>' . $this->h($checkState) . '</h2><p>Aktualizacja pobierze nową wersję core Reklamova CMS, wykona kopię bezpieczeństwa i sprawdzi stronę po zakończeniu.</p></div>'
            . '<form method="post" class="actions update-form" data-update-form>' . Csrf::field()
            . '<button name="action" value="check" data-progress-title="Sprawdzam aktualizacje" data-progress-message="Łączę się z serwerem aktualizacji Reklamova i sprawdzam dostępne wersje.">Sprawdź aktualizację</button>'
            . ($updateAvailable ? '<button name="action" value="apply" data-progress-title="Trwa aktualizacja CMS" data-progress-message="Pobieram paczkę, wykonuję kopię bezpieczeństwa i wdrażam nową wersję. Nie zamykaj tej karty.">Zaktualizuj CMS</button>' : '')
            . '</form></section>'
            . '<div class="grid update-grid">'
            . $this->metric('Obecna wersja', (string) $status['cms_version'])
            . $this->metric('Najnowsza wersja', $latestVersion)
            . $this->metric('Status kopii', $backupStatus)
            . $this->metric('Serwer aktualizacji', $connectionStatus)
            . '</div>'
            . '<section class="panel update-summary"><h2>Ostatnie sprawdzenie</h2><p>' . $this->h($lastCheckedAt) . '</p></section>';
        $content = str_replace(
            '<button name="action" value="apply"',
            '<button name="action" value="dry_run" data-progress-title="Sprawdzam bezpieczeństwo aktualizacji" data-progress-message="Pobieram paczkę testowo i sprawdzam wymagania bez zmiany plików.">Test aktualizacji</button><button name="action" value="apply"',
            $content
        );
        if (!$canManageUpdates) {
            $content = preg_replace(
                '#<form method="post" class="actions update-form".*?</form>#s',
                '<div class="update-client-note"><p>Dostępność aktualizacji obsługuje Reklamova. Klient nie musi sprawdzać szczegółów technicznych ani wykonywać operacji systemowych.</p></div>',
                $content
            ) ?? $content;
        }

        if ($error) {
            $content .= '<section class="panel error-panel"><h2>Aktualizacja została przerwana</h2><p>Dane strony nie zostały usunięte. Jeśli komunikat powtórzy się po ponownej próbie, skontaktuj się z Reklamova.</p>'
                . ($this->isInternalAdmin($user) ? '<pre>' . $this->h($error) . '</pre>' : '')
                . '</section>';
        }

        if ($result !== null && !$error) {
            $content .= '<section class="panel notice-panel"><h2>Gotowe</h2><p>' . ($updateAvailable ? 'Aktualizacja jest gotowa do uruchomienia.' : 'Ta instalacja działa na aktualnej wersji CMS.') . '</p></section>';
        }

        if ($this->isInternalAdmin($user)) {
            $content .= '<section class="panel technical-details"><details><summary>Informacje techniczne Reklamova</summary>'
                . '<h3>Status lokalny</h3><pre>' . $this->h(json_encode($status, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) . '</pre>'
                . '<h3>Health check</h3><pre>' . $this->h(json_encode($health, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) . '</pre>'
                . '<h3>Ostatnie sprawdzenie aktualizacji</h3><pre>' . $this->h(json_encode($cached, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) . '</pre>'
                . ($result !== null ? '<h3>Wynik bieżącej operacji</h3><pre>' . $this->h(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) . '</pre>' : '')
                . '</details></section>';
        }

        $content .= $this->updateProgressScript();

        $this->view->render('Aktualizacje CMS', $content, $user);
    }

    private function health(array $user): void
    {
        $this->system($user);
    }

    private function notFound(array $user): void
    {
        http_response_code(404);
        $this->view->render('Nie znaleziono', '<section class="panel"><p>Nie znaleziono ekranu panelu.</p></section>', $user);
    }

    private function handleModuleRoute(string $path, array $user, array $extensions): void
    {
        $routes = $extensions['routes'] ?? [];
        $handler = $routes[$path] ?? null;
        if (is_callable($handler)) {
            $routePermissions = $extensions['route_permissions'] ?? [];
            $routeMeta = is_array($routePermissions[$path] ?? null) ? $routePermissions[$path] : [];
            if (!$this->canAccessModuleRoute($user, $routeMeta)) {
                $this->notFound($user);
                return;
            }

            $permission = $this->permissionForModuleRoute($path, $routeMeta);
            if (!$this->permissions->can($user, $permission)) {
                $this->notFound($user);
                return;
            }

            $handler($this->view, $user);
            return;
        }

        $this->notFound($user);
    }

    /**
     * @param array<string, mixed> $routeMeta
     */
    private function canAccessModuleRoute(array $user, array $routeMeta): bool
    {
        if ($this->permissions->isInternalUser($user)) {
            return true;
        }

        if (!empty($routeMeta['internal_only'])) {
            return false;
        }

        return empty($routeMeta['requires_theme_placement'])
            || !empty($routeMeta['has_theme_placement'])
            || !empty($routeMeta['force_client_visible']);
    }

    private function isTechnicalRoute(string $path): bool
    {
        return in_array($path, ['/admin/settings', '/admin/modules', '/admin/installations', '/admin/installations/modules', '/admin/themes', '/admin/health'], true);
    }

    private function permissionForRoute(string $path): ?string
    {
        return match ($path) {
            '/admin', '/admin/' => 'view_dashboard',
            '/admin/pages', '/admin/pages/edit', '/admin/pages/preview' => 'manage_pages',
            '/admin/media' => 'manage_media',
            '/admin/settings' => 'manage_basic_settings',
            '/admin/modules' => 'manage_modules',
            '/admin/installations', '/admin/installations/modules' => 'manage_installations',
            '/admin/themes' => 'manage_theme',
            '/admin/system' => 'manage_updates',
            '/admin/updates' => 'manage_updates',
            '/admin/health' => 'view_system_health',
            '/admin/account' => 'view_dashboard',
            default => null,
        };
    }

    /**
     * @param array<string, mixed> $routeMeta
     */
    private function permissionForModuleRoute(string $path, array $routeMeta = []): string
    {
        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
        $permission = $routeMeta[$method] ?? $routeMeta['permission'] ?? null;
        if (is_string($permission) && $permission !== '') {
            return $permission;
        }

        $record = (new ContentRegistry())->recordForRoute($path, (string) ($routeMeta['module'] ?? ''));

        return (string) ($record['required_permission'] ?? 'manage_pages');
    }

    private function isInternalAdmin(array $user): bool
    {
        return $this->permissions->isInternalUser($user);
    }

    private function tableExists(string $table): bool
    {
        try {
            $statement = $this->pdo->prepare('SHOW TABLES LIKE ?');
            $statement->execute([$table]);
            return (bool) $statement->fetchColumn();
        } catch (\Throwable) {
            return false;
        }
    }

    private function quickAction(string $href, string $title, string $description): string
    {
        $table = ['/admin/pages' => 'cms_pages', '/admin/catalog/products' => 'catalog_products', '/admin/catalog/categories' => 'catalog_categories', '/admin/business/services' => 'business_services',
            '/admin/business/cases' => 'business_case_studies', '/admin/business/faqs' => 'business_faqs', '/admin/knowledge' => 'knowledge_articles', '/admin/mero/articles' => 'mero_articles', '/admin/media' => 'cms_media'][$href] ?? '';
        $count = $table !== '' ? $this->countTable($table) : 0;

        return '<a class="quick-card tone-' . AdminView::toneForPath($href) . '" href="' . $this->h($href) . '"><i class="tile">' . AdminView::iconForPath($href) . '</i>' . ($count > 0 ? '<em>' . $count . '</em>' : '') . '<b>' . $this->h($title) . '</b><span>' . $this->h($description) . '</span></a>';
    }

    private function updateProgressScript(): string
    {
        return <<<'HTML'
<script>
document.addEventListener('DOMContentLoaded', function () {
  document.querySelectorAll('[data-update-form]').forEach(function (form) {
    form.addEventListener('submit', function (event) {
      if (form.dataset.busy === '1') {
        event.preventDefault();
        return;
      }

      var submitter = event.submitter || form.querySelector('button[name="action"]');
      var action = submitter && submitter.value ? submitter.value : 'check';
      var hidden = form.querySelector('input[type="hidden"][name="action"]');
      if (!hidden) {
        hidden = document.createElement('input');
        hidden.type = 'hidden';
        hidden.name = 'action';
        form.appendChild(hidden);
      }
      hidden.value = action;

      var title = submitter && submitter.dataset.progressTitle ? submitter.dataset.progressTitle : 'Pracuję nad aktualizacją';
      var message = submitter && submitter.dataset.progressMessage ? submitter.dataset.progressMessage : 'To może potrwać chwilę.';
      var overlay = document.querySelector('[data-update-progress]');
      if (!overlay) {
        overlay = document.createElement('div');
        overlay.className = 'update-progress';
        overlay.setAttribute('data-update-progress', '');
        overlay.setAttribute('role', 'status');
        overlay.setAttribute('aria-live', 'polite');
        overlay.innerHTML = '<section class="update-progress__card"><div class="update-progress__spinner" aria-hidden="true"></div><span class="eyebrow">Reklamova CMS</span><h2 data-update-progress-title></h2><p data-update-progress-message></p><div class="update-progress__bar" aria-hidden="true"><span></span></div><ol><li data-step="download">Pobranie paczki</li><li data-step="backup">Kopia bezpieczeństwa</li><li data-step="files">Aktualizacja core</li><li data-step="health">Sprawdzenie strony</li></ol></section>';
        document.body.appendChild(overlay);
      }

      overlay.querySelector('[data-update-progress-title]').textContent = title;
      overlay.querySelector('[data-update-progress-message]').textContent = message;
      overlay.classList.add('is-visible');
      document.body.setAttribute('aria-busy', 'true');
      form.dataset.busy = '1';
      form.querySelectorAll('button').forEach(function (button) {
        button.disabled = true;
      });

      var steps = overlay.querySelectorAll('[data-step]');
      var index = 0;
      steps.forEach(function (step) { step.classList.remove('is-active'); });
      var timer = window.setInterval(function () {
        if (steps[index]) {
          steps[index].classList.add('is-active');
        }
        index = Math.min(index + 1, steps.length - 1);
      }, 1400);
      window.addEventListener('beforeunload', function () {
        window.clearInterval(timer);
      }, { once: true });
    });
  });
});
</script>
HTML;
    }

    private function metric(string $label, string $value): string
    {
        return '<div class="metric"><span>' . htmlspecialchars($label, ENT_QUOTES) . '</span><b>' . htmlspecialchars($value, ENT_QUOTES) . '</b></div>';
    }

    private function moduleSummary(array $modules): string
    {
        if ($modules === []) {
            return '<span class="muted">brak danych</span>';
        }

        $items = [];
        foreach ($modules as $slug => $version) {
            $items[] = '<span class="module-chip">' . $this->h((string) $slug) . ($version !== '' ? ' <small>' . $this->h((string) $version) . '</small>' : '') . '</span>';
        }

        return '<div class="module-chip-list">' . implode('', array_slice($items, 0, 8)) . (count($items) > 8 ? '<span class="module-chip">+' . (count($items) - 8) . '</span>' : '') . '</div>';
    }

    private function activeModuleVersions(): array
    {
        $versions = [];
        foreach ((new ModuleManager($this->container))->activeModules($this->pdo) as $slug => $module) {
            $versions[$slug] = (string) ($module['version'] ?? 'unknown');
        }

        return $versions;
    }

    private function moduleActive(string $slug): bool
    {
        return array_key_exists($slug, (new ModuleManager($this->container))->activeModules($this->pdo));
    }

    private function slugify(string $value): string
    {
        $value = strtolower(trim($value));
        $value = preg_replace('/[^a-z0-9]+/i', '-', $value) ?: 'page';
        return trim($value, '-') ?: 'page';
    }

}
