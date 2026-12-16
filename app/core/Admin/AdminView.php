<?php

declare(strict_types=1);

namespace Reklamova\Cms\Admin;

use Reklamova\Cms\Auth\Csrf;
use Reklamova\Cms\Auth\PermissionManager;
use Reklamova\Cms\Content\ContentRegistry;

final class AdminView
{
    private ContentRegistry $registry;

    public function __construct(private array $extraNavigation = [], private ?PermissionManager $permissions = null, private array $editor = [])
    {
        $this->registry = new ContentRegistry();
    }

    public function editor(string $name, mixed $default=null): mixed
    {
        return $this->editor[$name] ?? $default;
    }

    public function render(string $title, string $content, ?array $user = null): void
    {
        header('Content-Type: text/html; charset=utf-8');
        $adminCss = '/assets/core/admin.css?v=' . rawurlencode($this->adminAssetVersion());

        if (!$user) {
            echo '<!doctype html><html lang="pl"><head><meta charset="utf-8">'
                . '<meta name="viewport" content="width=device-width, initial-scale=1">'
                . '<title>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . ' - Reklamova CMS</title>'
                . '<link rel="icon" type="image/svg+xml" href="/assets/core/reklamova-favicon.svg?v=0c5b39298749">'
                . '<link rel="stylesheet" href="' . $adminCss . '">'
                . '</head><body>' . $content . '</body></html>';
            return;
        }

        header('Cache-Control: private, no-store');
        $nav = $this->navigation($user);
        $accountLabel = $this->isInternalUser($user) ? 'Agencja Reklamova' : 'Panel klienta';
        $displayName = htmlspecialchars((string) ($user['name'] ?: $user['email']), ENT_QUOTES, 'UTF-8');
        $account = '<form method="post" action="/admin/logout" class="logout">' . Csrf::field()
            . '<span><b>' . $displayName . '</b><small>' . htmlspecialchars($accountLabel, ENT_QUOTES, 'UTF-8') . '</small></span><button>Wyloguj</button></form>';
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '/admin', PHP_URL_PATH) ?: '/admin';
        if ($path !== '/admin' && $this->isInternalUser($user) && !str_contains($content, 'screen-help')) {
            $record = $this->registry->recordForRoute($path);
            if ($record) {
                $content = $this->registry->helpHtml($record, $this->isInternalUser($user) ? 'internal' : 'client') . $content;
            }
        }

        echo '<!doctype html><html lang="pl"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . ' - Reklamova CMS</title>'
            . '<link rel="icon" type="image/svg+xml" href="/assets/core/reklamova-favicon.svg?v=0c5b39298749">'
            . '<link rel="stylesheet" href="' . $adminCss . '">'
            . '<link rel="stylesheet" href="/assets/core/editor.css?v=091.1"><script defer src="/assets/core/editor.js?v=091.1"></script>'
            . '</head><body data-editor-index="' . htmlspecialchars((string)$this->editor('sitemap',''), ENT_QUOTES, 'UTF-8') . '" data-editor-mode="' . ($this->isInternalUser($user) ? 'agency' : 'client') . '" data-media-access="' . (int)($this->permissions?->can($user,'manage_media') ?? false) . '"><div class="layout">'
            . $nav
            . '<main class="main"><header class="topbar"><div class="topbar-title"><span class="topbar-kicker">Panel CMS</span><h1>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</h1></div><div class="topbar-actions"><a class="view-site-link" href="/" target="_blank" rel="noopener">Zobacz stronę</a>' . $account . '</div></header>'
            . '<section class="content">' . $content . '</section></main>'
            . '</div></body></html>';
    }

    private function navigation(array $user): string
    {
        return '<aside class="sidebar">' . $this->brandHtml() . '<nav>' . $this->groupedNavigation($user) . '</nav></aside>';
    }

    private function groupedNavigation(array $user): string
    {
        $groups = [
            '' => [
                $this->menuItem('/admin', 'Pulpit', 'view_dashboard', 10, true, true),
            ],
            'Treści' => [
                $this->menuItem('/admin/pages', 'Podstrony', 'manage_pages', 20, true, true),
                $this->menuItem('/admin/media', 'Biblioteka zdjęć i plików', 'manage_media', 55, true, true),
            ],
            'Oferta' => [],
            'Kontakt' => [],
            'Marketing' => [],
            'Ustawienia' => [
                $this->menuItem('/admin/settings', 'Dane strony', 'manage_basic_settings', 700, true, true),
                $this->menuItem('/admin/account', 'Moje konto', 'view_dashboard', 710, true, true),
            ],
            'Reklamova' => [
                $this->menuItem('/admin/installations', 'Instalacje CMS', 'manage_installations', 870, false, true, $this->centralPanelEnabled()),
                $this->menuItem('/admin/modules', 'Moduły strony', 'manage_modules', 880, false, true),
                $this->menuItem('/admin/themes', 'Motyw strony', 'manage_theme', 890, false, true),
                $this->menuItem('/admin/system', 'Aktualizacje CMS', 'manage_updates', 900, false, true),
                $this->menuItem('/admin/health', 'Stan systemu', 'view_system_health', 920, false, true),
            ],
        ];

        $nav = $this->extraNavigation;
        if ($this->editor('contact') && isset($this->editor['navigation'][$this->editor['contact']])) {
            array_shift($groups['Ustawienia']);
        }
        if (isset($nav['/admin/business'])) {
            if ($this->editor('home')) {
                unset($nav['/admin/business']);
            } else {
                $nav['/admin/business']['label'] = 'Pozostałe treści firmy';
                $nav['/admin/business']['sort_order'] = 48;
            }
        }
        if (isset($nav['/admin/leads']) && $this->editor('unread') && $this->canSeeMenuItem($user,$nav['/admin/leads'])) {
            $unread = ($this->editor('unread'))();
            $nav['/admin/leads']['label'] = 'Zapytania ofertowe'.($unread ? ' ('.$unread.' nowych)' : '');
            $nav['/admin/leads']['menu_group'] = 'Kontakt';
        }
        foreach (array_replace($nav,$this->editor('navigation',[])) as $href => $item) {
            $href = (string) $href;
            $data = is_array($item) ? $item : ['label' => (string) $item];
            $data['href'] = $href;
            $data['label'] = $this->friendlyMenuLabel((string) ($data['label'] ?? $href), $href);
            $data['permission'] = (string) ($data['permission'] ?? $this->permissionForPath($href));
            $data['menu_group'] = (string) ($data['menu_group'] ?? $this->groupForPath($href));
            $data['sort_order'] = (int) ($data['sort_order'] ?? 500);
            $data['visible_in_client_nav'] = (bool) ($data['visible_in_client_nav'] ?? true);
            $data['visible_in_admin_nav'] = (bool) ($data['visible_in_admin_nav'] ?? true);
            if ($href==='/admin/privacy') {
                $data['label']='Prywatność i cookies';
                $data['sort_order']=685;
                $data['menu_group']='Ustawienia';
            }
            $groups[$data['menu_group']][] = $data;
        }

        $currentPath = parse_url($_SERVER['REQUEST_URI'] ?? '/admin', PHP_URL_PATH) ?: '/admin';
        $links = '';
        $query = $_GET;
        $alias = $this->editor('owner_routes',[])[$currentPath.'?section='.((string)($query['section'] ?? ''))] ?? null;
        if ($alias) { $currentPath=$alias; $query=[]; }
        $matches = static function(string $href) use ($currentPath, $query): bool {
            parse_str((string)parse_url($href, PHP_URL_QUERY), $wanted);
            return $currentPath === parse_url($href,PHP_URL_PATH) && !array_diff_assoc($wanted, array_filter($query,'is_string'));
        };
        $specific = array_filter(array_keys($this->editor('navigation',[])), static fn($key)=>str_contains($key,'?') && $matches($key));
        foreach ($groups as $group => $items) {
            usort($items, static fn (array $a, array $b): int => ((int) ($a['sort_order'] ?? 500)) <=> ((int) ($b['sort_order'] ?? 500)));
            $groupLinks = '';
            foreach ($items as $item) {
                if (!$this->canSeeMenuItem($user, $item)) {
                    continue;
                }

                $href = (string) ($item['href'] ?? '#');
                $label = (string) ($item['label'] ?? $href);
                $active = $specific ? in_array($href,$specific,true) : ($matches($href) || ($href !== '/admin' && str_starts_with($currentPath,$href.'/') && !isset($this->editor['navigation'][$currentPath])));
                $groupLinks .= '<a href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '"' . ($active ? ' aria-current="page"' : '') . '>' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</a>';
            }

            if ($groupLinks !== '') {
                $group=['Treści'=>'Zarządzanie stroną','Kontakt'=>'Klienci'][$group] ?? $group;
                $section = $group !== '' ? '<div class="nav-section">' . htmlspecialchars($group, ENT_QUOTES, 'UTF-8') . '</div>' : '';
                $links .= $section . $groupLinks;
            }
        }

        return $links.'<button type="button" class="editor-help" data-guide>Pomoc</button>';
    }

    /**
     * @return array<string, mixed>
     */
    private function menuItem(string $href, string $label, string $permission, int $sortOrder, bool $clientVisible, bool $adminVisible = true, bool $enabled = true): array
    {
        $record = $this->registry->recordForRoute($href) ?? [];

        return [
            'href' => $href,
            'label' => $label,
            'description' => (string) ($record['public_description'] ?? ''),
            'where_it_appears' => (string) ($record['where_it_appears'] ?? ''),
            'icon' => (string) ($record['icon'] ?? ''),
            'permission' => $permission,
            'sort_order' => $sortOrder,
            'visible_in_client_nav' => $clientVisible,
            'visible_in_admin_nav' => $adminVisible && $enabled,
            'internal_only' => !$clientVisible,
            'module' => (string) ($record['technical_slug'] ?? 'core'),
            'nav_key' => (string) ($record['nav_key'] ?? $href),
        ];
    }

    /**
     * @param array<string, mixed> $item
     */
    private function canSeeMenuItem(array $user, array $item): bool
    {
        if ($this->permissions) {
            return $this->permissions->canSeeMenuItem($user, $item);
        }

        return empty($item['internal_only']) || $this->isInternalUser($user);
    }

    private function permissionForPath(string $href): string
    {
        return match (true) {
            str_contains($href, 'mero/leads') || str_contains($href, 'lead') => 'view_leads',
            str_contains($href, 'form') => 'manage_forms',
            str_contains($href, 'business') => 'manage_homepage',
            str_contains($href, 'knowledge') || str_contains($href, 'article') || str_contains($href, 'blog') => 'manage_blog',
            str_contains($href, 'categories') => 'manage_product_categories',
            str_contains($href, 'catalog') || str_contains($href, 'product') || str_contains($href, 'calculator') => 'manage_products',
            str_contains($href, 'landing') => 'manage_campaign_pages',
            str_contains($href, 'trust') => 'manage_reviews_trust',
            str_contains($href, 'privacy/scripts') => 'manage_privacy_scripts',
            str_contains($href, 'privacy') => 'manage_privacy_basic',
            default => 'manage_pages',
        };
    }

    private function groupForPath(string $href): string
    {
        return match (true) {
            str_contains($href, 'catalog') || str_contains($href, 'product') || str_contains($href, 'calculator') => 'Oferta',
            str_contains($href, 'lead') || str_contains($href, 'form') => 'Kontakt',
            str_contains($href, 'privacy') => 'Ustawienia',
            str_contains($href, 'landing') || str_contains($href, 'trust') => 'Marketing',
            str_contains($href, 'system') || str_contains($href, 'modules') || str_contains($href, 'themes') || str_contains($href, 'health') => 'Reklamova',
            default => 'Treści',
        };
    }

    private function friendlyMenuLabel(string $label, string $href): string
    {
        $normalized = trim($label);
        if (str_contains($href, '/admin/mero/leads') || str_contains($href, '/admin/leads')) {
            return str_starts_with($label,'Zapytania ofertowe') ? $label : 'Zapytania ofertowe';
        }
        if (str_contains($href, '/admin/mero/articles') || str_contains($href, '/admin/knowledge')) {
            return 'Poradnik';
        }
        if (str_contains($href, '/admin/mero/calculator')) {
            return 'Kalkulator budowy';
        }

        return match ($normalized) {
            'Strony' => 'Podstrony',
            'Strona firmowa' => 'Strona główna',
            'Landing page', 'Landing pages' => 'Strony kampanii',
            'Zaufanie', 'Trust Center', 'Opinie i referencje' => 'Opinie i wiarygodność',
            'Katalog' => str_contains($href, 'categories') ? 'Kategorie produktów' : 'Produkty',
            'Leady', 'MERO Leady' => 'Zapytania',
            'MERO Poradnik' => 'Poradnik',
            'MERO Kalkulator' => 'Kalkulator budowy',
            'Ustawienia strony' => 'Dane strony',
            default => $normalized,
        };
    }

    private function isInternalUser(array $user): bool
    {
        if ($this->permissions) {
            return $this->permissions->isInternalUser($user);
        }

        $role = strtolower((string) ($user['role'] ?? 'editor'));
        return in_array($role, ['super_admin', 'reklamova_admin', 'reklamova', 'developer'], true);
    }

    private function adminAssetVersion(): string
    {
        $root = dirname(__DIR__, 3);
        foreach ([$root . '/public_html/assets/core/admin.css', $root . '/public/assets/core/admin.css'] as $path) {
            if (is_file($path)) {
                return (string) filemtime($path);
            }
        }

        return '1';
    }

    private function brandHtml(): string
    {
        $config = $this->appConfig();
        $clientName = (string) ($config['client_name'] ?? $config['name'] ?? 'Reklamova CMS');
        $clientLogo = $this->isCentralCmsHost() ? '' : $this->resolveClientLogo($config, $clientName);
        if ($this->isCentralCmsHost()) {
            $clientName = 'Reklamova CMS';
        }
        $clientText = '<span class="brand-client-text"' . ($clientLogo !== '' ? ' hidden' : '') . '>' . htmlspecialchars($clientName, ENT_QUOTES, 'UTF-8') . '</span>';
        $client = $clientLogo !== ''
            ? '<img class="brand-client-logo" src="' . htmlspecialchars($clientLogo, ENT_QUOTES, 'UTF-8') . '" alt="' . htmlspecialchars($clientName, ENT_QUOTES, 'UTF-8') . '" onerror="this.hidden=true;this.nextElementSibling.hidden=false">' . $clientText
            : $clientText;

        return '<a class="brand" href="/admin" aria-label="' . htmlspecialchars($clientName, ENT_QUOTES, 'UTF-8') . ' x Reklamova CMS">'
            . '<span class="brand-client">' . $client . '</span>'
            . '<span class="brand-separator">x</span>'
            . '<span class="brand-core"><img src="/assets/core/reklamova-logo.svg" alt="Reklamova"></span>'
            . '</a>';
    }

    /**
     * @return array<string, mixed>
     */
    private function appConfig(): array
    {
        $path = dirname(__DIR__, 3) . '/app/config/app.php';
        if (!is_file($path)) {
            return [];
        }

        $config = require $path;

        return is_array($config) ? $config : [];
    }

    private function resolveClientLogo(array $config, string $clientName): string
    {
        $configured = [
            $config['client_logo'] ?? '',
            $config['header_logo'] ?? '',
            $config['brand_logo'] ?? '',
            $config['logo'] ?? '',
            $config['branding']['logo'] ?? '',
            $config['theme']['logo'] ?? '',
        ];

        if (str_contains(strtolower($clientName), 'mero')) {
            $configured[] = 'assets/images/mero-logo.svg';
            $configured[] = 'assets/client/mero-logo.svg';
        }

        foreach ($configured as $logo) {
            $resolved = $this->publicLogoUrl((string) $logo);
            if ($resolved !== '') {
                return $resolved;
            }
        }

        return '';
    }

    private function publicLogoUrl(string $logo): string
    {
        $logo = trim($logo);
        if ($logo === '') {
            return '';
        }

        if (str_starts_with($logo, 'http://') || str_starts_with($logo, 'https://') || str_starts_with($logo, 'data:')) {
            return $logo;
        }

        $url = '/' . ltrim($logo, '/');
        $relative = ltrim(parse_url($url, PHP_URL_PATH) ?: '', '/');
        foreach ($this->publicRoots() as $root) {
            if (is_file($root . '/' . $relative)) {
                return $url;
            }
        }

        return '';
    }

    /**
     * @return array<int, string>
     */
    private function publicRoots(): array
    {
        $root = dirname(__DIR__, 3);

        return array_values(array_filter([$root . '/public_html', $root . '/public'], 'is_dir'));
    }

    private function isCentralCmsHost(): bool
    {
        $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));

        return $host === 'cms.reklamova.pl' || str_starts_with($host, 'cms.reklamova.pl:');
    }

    private function centralPanelEnabled(): bool
    {
        $config = $this->appConfig();

        return $this->isCentralCmsHost() || !empty($config['central_panel_enabled']);
    }
}
