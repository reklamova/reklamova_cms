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
        $path = rtrim((string) parse_url($_SERVER['REQUEST_URI'] ?? '/admin', PHP_URL_PATH), '/') ?: '/admin';
        $lead = '';
        if ($path !== '/admin' && !str_contains($content, 'system-hero') && !str_contains($content, 'rkv-hint') && !isset($_GET['id']) && !isset($_GET['new'])) {
            $lead = (string) ($this->registry->recordForRoute($path)['public_description'] ?? '');
        }
        $back = isset($_GET['id']) || isset($_GET['new']) ? $path : (str_ends_with($path, '/edit') ? substr($path, 0, -5) : '');
        $back = $back !== '' ? '<a class="topbar-back" href="' . htmlspecialchars($back, ENT_QUOTES, 'UTF-8') . '">Wróć do listy</a>' : '';
        $lead = $lead !== '' ? '<p class="topbar-lead">' . htmlspecialchars($lead, ENT_QUOTES, 'UTF-8') . '</p>' : '';

        echo '<!doctype html><html lang="pl"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . ' - Reklamova CMS</title>'
            . '<link rel="icon" type="image/svg+xml" href="/assets/core/reklamova-favicon.svg?v=0c5b39298749">'
            . '<link rel="stylesheet" href="' . $adminCss . '">'
            . '<link rel="stylesheet" href="/assets/core/editor.css?v=' . rawurlencode($this->adminAssetVersion('editor.css')) . '"><script defer src="/assets/core/editor.js?v=' . rawurlencode($this->adminAssetVersion('editor.js')) . '"></script>'
            . '</head><body data-editor-index="' . htmlspecialchars((string)$this->editor('sitemap',''), ENT_QUOTES, 'UTF-8') . '" data-editor-mode="' . ($this->isInternalUser($user) ? 'agency' : 'client') . '" data-media-access="' . (int)($this->permissions?->can($user,'manage_media') ?? false) . '"><div class="layout">'
            . $this->sidebar($user)
            . '<main class="main">' . $this->utilityBar($user, $path)
            . '<header class="topbar"' . ($path === '/admin' ? ' hidden' : '') . '><div class="topbar-title">' . $back . '<h1>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</h1>' . $lead . '</div><div class="topbar-actions"></div></header>'
            . '<section class="content">' . $content . '</section></main>'
            // Bez defer: porządkuje listy przed pierwszym wyświetleniem ekranu.
            . '</div><script src="/assets/core/admin.js?v=' . rawurlencode($this->adminAssetVersion('admin.js')) . '"></script></body></html>';
    }

    private function sidebar(array $user): string
    {
        $name = htmlspecialchars((string) ($user['name'] ?: $user['email']), ENT_QUOTES, 'UTF-8');

        return '<aside class="sidebar">' . $this->brandHtml()
            . '<button type="button" class="sidebar-toggle" aria-expanded="false" aria-controls="cms-navigation">Menu</button>'
            . '<nav id="cms-navigation" aria-label="Menu panelu">' . $this->groupedNavigation($user) . '</nav>'
            . '<div class="sidebar-foot"><button type="button" class="editor-help" data-guide>' . self::icon('help') . '<span><b>Pomoc</b><small>Jak poprawić coś na stronie</small></span></button>'
            . '<form method="post" action="/admin/logout" class="logout">' . Csrf::field() . self::avatar($name) . '<span title="' . $name . '"><b>' . $name . '</b></span><button>Wyloguj</button></form></div></aside>';
    }

    /** Pasek nad każdym ekranem: szukanie po całej stronie, wejście na witrynę, konto. */
    private function utilityBar(array $user, string $path): string
    {
        $name = htmlspecialchars((string) ($user['name'] ?: $user['email']), ENT_QUOTES, 'UTF-8');
        $search = $path === '/admin' ? '<span class="utility-date">' . self::today() . '</span>'
            : '<form class="utility-search" role="search" method="get" action="/admin">' . self::icon('search') . '<input type="search" name="q" aria-label="Szukaj na całej stronie" placeholder="Szukaj tekstu, strony lub produktu"></form>';

        return '<div class="utility">' . $search
            . '<a class="view-site-link" href="/" target="_blank" rel="noopener">' . self::icon('external') . '<span>Zobacz stronę</span></a>'
            . '<a class="utility-account" href="/admin/account" title="Moje konto">' . self::avatar($name) . '<span>' . $name . '</span></a></div>';
    }

    private static function today(): string
    {
        $days = ['niedziela', 'poniedziałek', 'wtorek', 'środa', 'czwartek', 'piątek', 'sobota'];
        $months = ['stycznia', 'lutego', 'marca', 'kwietnia', 'maja', 'czerwca', 'lipca', 'sierpnia', 'września', 'października', 'listopada', 'grudnia'];

        return $days[(int) date('w')] . ', ' . date('j') . ' ' . $months[(int) date('n') - 1];
    }

    /** Inicjały na stałym dla danej osoby kolorze. Przyjmuje tekst już zabezpieczony. */
    public static function avatar(string $safeName): string
    {
        $name = trim(html_entity_decode($safeName, ENT_QUOTES, 'UTF-8'));
        $letters = '';
        foreach (array_slice(preg_split('/[\s@._-]+/u', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 2) as $part) {
            $letters .= mb_strtoupper(mb_substr($part, 0, 1));
        }
        $tones = ['blue', 'coral', 'green', 'violet', 'amber', 'teal', 'pink'];

        return '<i class="avatar tone-' . $tones[crc32($name) % count($tones)] . '" aria-hidden="true">' . htmlspecialchars($letters ?: '?', ENT_QUOTES, 'UTF-8') . '</i>';
    }

    /** Miniatura na liście. Bez zdjęcia pokazuje ikonę rodzaju treści. */
    public static function thumb(string $image, string $screen): string
    {
        return preg_match('~^/(?!/)[^?#"<>]+\.(?:png|jpe?g|webp|gif|avif|svg)$~iD', $image)
            ? '<img class="thumb" loading="lazy" decoding="async" alt="" src="' . htmlspecialchars(Thumbnail::url($image), ENT_QUOTES, 'UTF-8') . '">'
            : '<i class="thumb tone-' . self::toneForPath($screen) . '" aria-hidden="true">' . self::iconForPath($screen) . '</i>';
    }

    /** Każdy rodzaj treści ma jeden kolor w menu, na kafelkach i na listach. */
    public static function toneForPath(string $href): string
    {
        return match (true) {
            $href === '/admin' || str_starts_with($href, '/admin/pages/edit') => 'blue',
            str_contains($href, 'media') => 'sky',
            str_contains($href, 'categor') => 'amber',
            str_contains($href, 'lead') || str_contains($href, 'form') => 'coral',
            str_contains($href, 'product') || str_contains($href, 'catalog') => 'orange',
            str_contains($href, 'knowledge') || str_contains($href, 'article') || str_contains($href, 'news') || str_contains($href, 'blog') => 'green',
            str_contains($href, 'cases') || str_contains($href, 'realiz') => 'pink',
            str_contains($href, 'services') || str_contains($href, 'calculator') => 'teal',
            str_contains($href, 'faq') => 'violet',
            str_contains($href, 'promo') || str_contains($href, 'landing') => 'coral',
            str_contains($href, 'trust') => 'amber',
            str_contains($href, 'pages') => 'indigo',
            default => 'slate',
        };
    }

    /** Ikony liniowe 24x24. Nazwa nieznana daje ikonę strony. */
    public static function icon(string $name): string
    {
        $paths = [
            'home' => '<path d="m4 11 8-7 8 7v8a1 1 0 0 1-1 1h-4v-6H9v6H5a1 1 0 0 1-1-1z"/>',
            'page' => '<path d="M6 3h8l5 5v12a1 1 0 0 1-1 1H6a1 1 0 0 1-1-1V4a1 1 0 0 1 1-1zM14 3v5h5M9 13h6M9 17h4"/>',
            'image' => '<rect x="3" y="4" width="18" height="16" rx="2"/><circle cx="8.500" cy="9.500" r="1.500"/><path d="m4 18 5-5 3 3 4-4 4 4"/>',
            'product' => '<path d="m12 3 8 4.500v9L12 21l-8-4.500v-9zM4 7.500l8 4.500 8-4.500M12 12v9"/>',
            'folder' => '<path d="M3 6a1 1 0 0 1 1-1h5l2 3h9a1 1 0 0 1 1 1v9a1 1 0 0 1-1 1H4a1 1 0 0 1-1-1z"/>',
            'mail' => '<rect x="3" y="5" width="18" height="14" rx="2"/><path d="m4 7 8 6 8-6"/>',
            'book' => '<path d="M12 6c-2-1.500-5-2-8-2v14c3 0 6 .5 8 2 2-1.500 5-2 8-2V4c-3 0-6 .5-8 2zM12 6v14"/>',
            'star' => '<path d="m12 3.500 2.600 5.300 5.900.9-4.200 4.100 1 5.800-5.300-2.800-5.300 2.800 1-5.800L3.500 9.700l5.900-.9z"/>',
            'case' => '<rect x="3" y="7" width="18" height="13" rx="2"/><path d="M9 7V5a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2M3 12.500h18"/>',
            'question' => '<path d="M4 5h16v12h-8l-4 3.500V17H4zM10 9.500a2 2 0 1 1 2.500 2c-.4.1-.5.3-.5.7M12 14.500v.01"/>',
            'tag' => '<path d="M4 4h8l8 8-8 8-8-8zM8.500 8.500v.01"/>',
            'layers' => '<path d="m12 4 9 4.500-9 4.500-9-4.500zM3 13l9 4.500 9-4.500"/>',
            'download' => '<path d="M12 4v11M7.500 11l4.500 4.500 4.500-4.500M4 20h16"/>',
            'calculator' => '<rect x="5" y="3" width="14" height="18" rx="2"/><path d="M8.500 7h7M9 12v.01M12 12v.01M15 12v.01M9 16v.01M12 16v.01M15 16v.01"/>',
            'megaphone' => '<path d="M4 10v4h3l9 4.500v-13L7 10zM19 10v4M8 14l1 6h2"/>',
            'settings' => '<path d="M4 7h9M17 7h3M4 17h3M11 17h9"/><circle cx="15" cy="7" r="2"/><circle cx="9" cy="17" r="2"/>',
            'tool' => '<path d="M14.500 6.500a4 4 0 0 1 5-1l-3 3 .5 2 2 .5 3-3a4.500 4.500 0 0 1-6 5.500L9 21a2.100 2.100 0 0 1-3-3l7.500-7a4.500 4.500 0 0 1 1-4.500z" transform="translate(-1.500 -.5)"/>',
            'help' => '<circle cx="12" cy="12" r="9"/><path d="M9.500 9.500a2.500 2.500 0 1 1 3.500 2.300c-.7.3-1 .8-1 1.700M12 16.800v.01"/>',
            'external' => '<path d="M9 5H5v14h14v-4M13 4h7v7M20 4l-9 9"/>',
            'search' => '<circle cx="11" cy="11" r="7"/><path d="m16.500 16.500 4 4"/>',
        ];

        return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.700" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . ($paths[$name] ?? $paths['page']) . '</svg>';
    }

    public static function iconForPath(string $href): string
    {
        return self::icon(match (true) {
            $href === '/admin' || str_starts_with($href, '/admin/pages/edit') => 'home',
            str_contains($href, 'media') => 'image',
            str_contains($href, 'categor') => 'folder',
            str_contains($href, 'product') => 'product',
            str_contains($href, 'lead') || str_contains($href, 'form') => 'mail',
            str_contains($href, 'knowledge') || str_contains($href, 'article') || str_contains($href, 'news') || str_contains($href, 'blog') => 'book',
            str_contains($href, 'cases') || str_contains($href, 'realiz') => 'star',
            str_contains($href, 'services') => 'case',
            str_contains($href, 'faq') => 'question',
            str_contains($href, 'promo') => 'tag',
            str_contains($href, 'catalog') || str_contains($href, 'download') => 'download',
            str_contains($href, 'calculator') => 'calculator',
            str_contains($href, 'landing') => 'megaphone',
            str_contains($href, 'home') => 'home',
            str_contains($href, 'business') || str_contains($href, 'trust') => 'layers',
            default => 'page',
        });
    }

    private function groupedNavigation(array $user): string
    {
        $groups = [
            '' => [
                $this->menuItem('/admin', 'Start', 'view_dashboard', 10, true, true),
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
            $nav['/admin/leads']['label'] = 'Zapytania ofertowe';
            $nav['/admin/leads']['count'] = (int) $unread;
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

        $currentPath = rtrim((string) parse_url($_SERVER['REQUEST_URI'] ?? '/admin', PHP_URL_PATH), '/') ?: '/admin';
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
            // Rzadko używane ekrany czekają zwinięte, żeby menu pokazywało to, co można edytować na stronie.
            $folded = in_array($group, ['Ustawienia', 'Reklamova'], true);
            $groupLinks = '';
            $groupActive = false;
            foreach ($items as $item) {
                if (!$this->canSeeMenuItem($user, $item)) {
                    continue;
                }

                $href = (string) ($item['href'] ?? '#');
                $label = (string) ($item['label'] ?? $href);
                $active = $specific ? in_array($href,$specific,true) : ($matches($href) || ($href !== '/admin' && str_starts_with($currentPath,$href.'/') && !isset($this->editor['navigation'][$currentPath])));
                $groupActive = $groupActive || $active;
                $count = (int) ($item['count'] ?? 0);
                $groupLinks .= '<a href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '" class="tone-' . self::toneForPath($href) . '"' . ($active ? ' aria-current="page"' : '') . '>' . ($folded ? '' : self::iconForPath($href))
                    . '<span>' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</span>' . ($count > 0 ? '<span class="nav-count" aria-label="' . $count . ' nowych">' . $count . '</span>' : '') . '</a>';
            }

            if ($groupLinks !== '') {
                $group=['Treści'=>'Twoja strona','Kontakt'=>'Klienci'][$group] ?? $group;
                $heading = htmlspecialchars($group, ENT_QUOTES, 'UTF-8');
                $links .= $folded
                    ? '<details class="nav-group"' . ($groupActive ? ' open' : '') . '><summary>' . self::icon($group === 'Reklamova' ? 'tool' : 'settings') . $heading . '</summary>' . $groupLinks . '</details>'
                    : ($group !== '' ? '<div class="nav-section">' . $heading . '</div>' : '') . $groupLinks;
            }
        }

        return $links;
    }

    /**
     * Ekrany z treścią strony, które to konto może otworzyć (także z modułów klienta).
     *
     * @return array<string, string>
     */
    public function contentNavigation(array $user): array
    {
        $found = [];
        foreach (array_replace($this->extraNavigation, $this->editor('navigation', [])) as $href => $item) {
            $href = (string) $href;
            $item = is_array($item) ? $item : ['label' => (string) $item];
            $item['permission'] = (string) ($item['permission'] ?? $this->permissionForPath($href));
            $group = (string) ($item['menu_group'] ?? $this->groupForPath($href));
            if ($href !== '/admin/business' && in_array($group, ['Treści', 'Oferta', 'Marketing'], true) && $this->canSeeMenuItem($user, $item)) {
                $found[$href] = $this->friendlyMenuLabel((string) ($item['label'] ?? $href), $href);
            }
        }

        return $found;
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

    private function adminAssetVersion(string $file = 'admin.css'): string
    {
        foreach ($this->publicRoots() as $root) {
            $path = $root . '/assets/core/' . $file;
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

        return '<a class="brand" href="/admin" aria-label="' . htmlspecialchars($clientName, ENT_QUOTES, 'UTF-8') . ', panel strony">'
            . '<span class="brand-client">' . $client . '</span>'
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

        return array_values(array_unique(array_filter([rtrim((string) ($_SERVER['DOCUMENT_ROOT'] ?? ''), '/'), $root . '/public_html', $root . '/public'], static fn (string $dir): bool => $dir !== '' && is_dir($dir))));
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
