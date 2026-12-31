<?php
declare(strict_types=1);

namespace Reklamova\Cms\Admin;

use PDO;
use Reklamova\Cms\Auth\AuthManager;
use Reklamova\Cms\Auth\PermissionManager;
use Reklamova\Cms\Modules\ModuleManager;
use Reklamova\Cms\Pages\PageRepository;

/** One link per public URL. Modules keep ownership of their routes and forms. */
final class EditorialMap
{
    private array $editor;
    private array $permissions = [];

    public function __construct(private PDO $pdo, private array $extensions, private PermissionManager $access, private array $user)
    {
        $this->editor = $extensions['editor'] ?? [];
    }

    public function allowed(string $href): bool
    {
        $path = (string)parse_url($href, PHP_URL_PATH);
        if (isset($this->permissions[$path])) {
            return $this->permissions[$path];
        }
        $meta = $this->extensions['route_permissions'][$path] ?? null;
        return $this->permissions[$path] = isset($meta['GET'],$this->extensions['routes'][$path])
            && ($this->access->isInternalUser($this->user) || (empty($meta['internal_only']) && empty($meta['is_orphaned'])))
            && $this->access->can($this->user, $meta['GET']);
    }

    public function options(): array
    {
        $items = $this->editor['navigation'] ?? [];
        foreach (['services'=>['Oferta i usługi',30], 'cases'=>['Realizacje',35], 'faqs'=>['Najczęstsze pytania',40]] as $type => [$label,$order]) {
            $href = '/admin/business/'.$type;
            if ($this->allowed($href) && !in_array($href, $this->editor['unused'] ?? [], true)) {
                $items[$href] = [$label,'Treści',$order];
            }
        }
        $this->editor['navigation'] = [];
        foreach ($items as $href => [$label,$group,$order]) {
            if ($this->allowed($href)) {
                $meta = $this->extensions['route_permissions'][parse_url($href,PHP_URL_PATH)];
                $this->editor['navigation'][$href] = ['label'=>$label,'menu_group'=>$group,'sort_order'=>$order,'permission'=>$meta['GET']];
            }
        }
        $this->editor['public_index']=fn(): array=>$this->pages();
        return $this->editor;
    }

    /** Full index always stays available to links from the public site. */
    public function standardPages(): array
    {
        $rows = $this->pages();
        if (empty($this->editor['standard_pages'])) {
            // Produkty i kategorie mają własną listę w menu. Zwykłe podstrony idą na początek.
            $rows = array_filter($rows, static fn(array $row): bool => !str_starts_with($row['editor_url'] ?? '', '/admin/catalog/'));
            $rank = static fn(array $row): int => ($row['slug'] ?? '') === 'home' ? 0 : (isset($row['editor_url']) ? 2 : 1);
            uasort($rows, static fn(array $a, array $b): int => $rank($a) <=> $rank($b));
            return $rows;
        }
        return array_filter($rows,fn($item,$url)=>!isset($item['editor_url']) || in_array($url,$this->editor['standard_pages'],true),ARRAY_FILTER_USE_BOTH);
    }

    /** Match decoded paths from installed modules, including imported product names. */
    public static function pathKey(string $path): ?string
    {
        // Only a leading double slash changes the origin. Imported catalog paths
        // may contain empty interior segments that identify distinct records.
        if (!preg_match('~^/(?!/)[\pL\pN\p{Pd}._/ +,&!=]*$~uD', $path)
            || str_contains($path, '..') || preg_match('~/(?:\./|\.$)~', $path)) {
            return null;
        }
        return $path === '/' ? '/' : rtrim($path, '/');
    }

    public function pages(): array
    {
        $entries = [];
        $add = function(string $url, string $title, string $edit, string $group, string $status='published', bool $menu=false) use (&$entries) {
            $url = self::pathKey($url);
            if ($url === null || !$this->allowed($edit)) {
                return;
            }
            $entries[$url] = ['title'=>$title, 'slug'=>trim($url,'/') ?: 'home', 'status'=>$status, 'show_in_menu'=>$menu,
                'editor_url'=>$edit, 'group'=>$group];
        };
        if (isset($this->editor['pages'])) {
            ($this->editor['pages'])($add);
        }
        $sources = [
            ['/admin/business/services','business_services','title','slug','/uslugi/','Oferta i usługi'],
            ['/admin/business/cases','business_case_studies','title','slug','/realizacje/','Realizacje'],
            ['/admin/business/areas','business_service_areas','name','slug','/lokalizacje/','Obszar działania'],
            ['/admin/catalog/products','catalog_products','name','full_path','/nasza-oferta/','Produkty'],
            ['/admin/catalog/categories','catalog_categories','name','full_path','/nasza-oferta/','Kategorie'],
            ['/admin/knowledge','knowledge_articles','title','slug','/poradnik/','Poradnik'],
            ['/admin/landing-pages','landing_pages','name','slug','/lp/','Kampanie'],
        ];
        foreach ($sources as [$edit, $table, $name, $slug, $prefix, $label]) {
            if (!$this->allowed($edit) || in_array($edit,$this->editor['unused'] ?? [],true)) {
                continue;
            }
            try {
                $rows = $this->pdo->query("SELECT id,$name AS title,$slug AS slug,status FROM $table ORDER BY id");
            } catch (\PDOException $e) {
                if (!in_array($e->getCode(),['42S02','42S22'],true)) { throw $e; }
                error_log('CMS skipped incompatible editorial source '.$table);
                continue;
            }
            $aliases = [];
            foreach ($rows as $item) {
                if ($item['slug'] !== '') {
                    // Browsers discard raw tabs in legacy links. Never override an exact path.
                    $slugValue = (string) $item['slug'];
                    if ($table === 'catalog_products' && str_contains($slugValue, "\t")) {
                        $alias = $prefix.ltrim(str_replace("\t", '', $slugValue), '/');
                        $aliases[$alias] = array_key_exists($alias, $aliases) ? null : $item;
                        continue;
                    }
                    $add($prefix.ltrim($slugValue,'/'), $item['title'], $edit.'?id='.(int)$item['id'], $label, $item['status']);
                }
            }
            foreach ($aliases as $alias => $item) {
                if ($item !== null && !isset($entries[$alias])) {
                    $add($alias, $item['title'], $edit.'?id='.(int)$item['id'], $label, $item['status']);
                }
            }
        }
        if ($this->access->can($this->user,'manage_pages')) {
            foreach ((new PageRepository($this->pdo))->all() as $row) {
                $url = $row['slug']==='home' ? '/' : '/'.trim($row['slug'],'/');
                $entries[$url] ??= $row;
            }
        }
        return $entries;
    }

    /**
     * Szuka miejsca edycji po tytule, adresie albo fragmencie tekstu ze strony.
     *
     * @return array<int, array{title:string,edit:string,group:string,status:string,snippet:string}>
     */
    public function search(string $query, int $limit = 20): array
    {
        $query = trim((string) preg_replace('/\s+/u', ' ', $query));
        if ($query === '') {
            return [];
        }
        $wantedUrl = '';
        if (preg_match('~^(?:https?://|www\.|/)~i', $query)) {
            $path = str_starts_with($query, '/') ? $query : (string) parse_url(preg_match('~^https?://~i', $query) ? $query : 'https://' . $query, PHP_URL_PATH);
            $wantedUrl = '/' . trim(rawurldecode((string) strtok($path, '?#')), '/');
        }
        $found = [];
        $add = function (string $edit, string $title, string $group, string $status = 'published', string $snippet = '') use (&$found): void {
            if ($title !== '' && ($edit === '/admin/pages/edit' || str_starts_with($edit, '/admin/pages/edit?') || $this->allowed($edit))) {
                $found[$edit] ??= compact('title', 'edit', 'group', 'status', 'snippet');
            }
        };

        $exact = [];
        $partial = [];
        foreach ($this->pages() as $url => $row) {
            $item = [$row['editor_url'] ?? '/admin/pages/edit?id=' . (int) $row['id'], (string) $row['title'], $row['group'] ?? 'Podstrona', (string) $row['status']];
            if ($wantedUrl !== '') {
                if ($url === $wantedUrl) { $exact[] = $item; }
            } elseif (mb_stripos((string) $row['title'], $query) === 0) {
                $exact[] = $item;
            } elseif (mb_stripos((string) $row['title'], $query) !== false) {
                $partial[] = $item;
            }
        }
        foreach ([...$exact, ...$partial] as $item) {
            $add(...$item);
        }
        if ($wantedUrl !== '') {
            return array_slice(array_values($found), 0, $limit);
        }

        $sources = [
            ['/admin/pages/edit', 'cms_pages', 'title', ['excerpt', 'blocks_json', 'content'], 'Podstrona'],
            ['/admin/catalog/products', 'catalog_products', 'name', ['sku', 'summary', 'description', 'specs_json'], 'Produkty'],
            ['/admin/catalog/categories', 'catalog_categories', 'name', ['summary', 'description'], 'Kategorie'],
            ['/admin/business/services', 'business_services', 'title', ['summary', 'description'], 'Oferta i usługi'],
            ['/admin/business/cases', 'business_case_studies', 'title', ['summary', 'challenge', 'solution', 'result'], 'Realizacje'],
            ['/admin/business/areas', 'business_service_areas', 'name', ['summary', 'description'], 'Obszar działania'],
            ['/admin/business/faqs', 'business_faqs', 'question', ['question', 'answer'], 'Najczęstsze pytania'],
            ['/admin/business/testimonials', 'business_testimonials', 'author', ['author', 'quote'], 'Opinie'],
            ['/admin/business/team', 'business_team_members', 'name', ['name', 'role', 'bio'], 'Zespół'],
            ['/admin/business/ctas', 'business_ctas', 'headline', ['headline', 'text', 'button_label'], 'Przyciski kontaktowe'],
            ['/admin/knowledge', 'knowledge_articles', 'title', ['excerpt', 'content'], 'Poradnik'],
        ];
        $like = '%' . addcslashes($query, '%_\\') . '%';
        foreach ($sources as [$edit, $table, $title, $fields, $label]) {
            $open = $table === 'cms_pages' ? $this->access->can($this->user, 'manage_pages') : ($this->allowed($edit) && !in_array($edit, $this->editor['unused'] ?? [], true));
            if (!$open || count($found) >= $limit) {
                continue;
            }
            try {
                $statement = $this->pdo->prepare("SELECT id,$title AS found_title,status," . implode(',', $fields) . " FROM $table WHERE " . implode(' LIKE ? OR ', $fields) . " LIKE ? ORDER BY id LIMIT $limit");
                $statement->execute(array_fill(0, count($fields), $like));
            } catch (\PDOException $e) {
                // Starsza instalacja może nie mieć tabeli lub kolumny.
                if (!in_array($e->getCode(), ['42S02', '42S22'], true)) { throw $e; }
                continue;
            }
            foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $snippet = '';
                foreach ($fields as $field) {
                    $snippet = $snippet ?: self::snippet((string) $row[$field], $query);
                }
                if ($snippet !== '') {
                    $add($edit . '?id=' . (int) $row['id'], (string) $row['found_title'], $label, (string) $row['status'], $snippet);
                }
            }
        }
        if (is_callable($this->editor['search'] ?? null)) {
            ($this->editor['search'])($query, $add);
        }

        return array_slice(array_values($found), 0, $limit);
    }

    /** Zdanie wokół szukanego tekstu. Pusty wynik oznacza trafienie w znaczniki lub nazwę pola, nie w treść. */
    private static function snippet(string $value, string $query): string
    {
        $texts = [$value];
        $decoded = json_decode($value, true);
        if (is_array($decoded)) {
            $texts = [];
            array_walk_recursive($decoded, static function (mixed $text, int|string $key) use (&$texts): void {
                if (is_string($text) && !in_array($key, ['type', 'url', 'media_url', 'button_url', 'form_type', 'cta_variant'], true)) { $texts[] = $text; }
            });
        }
        foreach ($texts as $text) {
            $plain = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', $text)), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
            $at = mb_stripos($plain, $query);
            if ($at !== false) {
                $from = max(0, $at - 50);
                $cut = mb_substr($plain, $from, 160);
                return ($from > 0 ? '…' : '') . $cut . ($from + 160 < mb_strlen($plain) ? '…' : '');
            }
        }

        return '';
    }

    public static function toolbar(PDO $pdo, array $container): string
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' || empty($_COOKIE[session_name()]) || headers_sent()) {
            return '';
        }
        try {
            $user = (new AuthManager($pdo))->user();
            if (!$user) {
                return '';
            }
            $access = new PermissionManager($pdo, $container);
            $ext = (new ModuleManager($container))->adminExtensions($pdo);
            $map = new self($pdo, $ext, $access, $user);
            $path = rawurldecode(parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/');
            $key = self::pathKey($path);
            $item = $key !== null ? ($map->pages()[$key] ?? null) : null;
            $link = $item ? ($item['editor_url'] ?? '/admin/pages/edit?id='.(int)$item['id']) : '';
            $actions = $link ? '<a href="'.htmlspecialchars($link,ENT_QUOTES).'">Edytuj tę stronę</a>' : '';
            if ($map->allowed('/admin/business/cases')) {
                $actions .= '<a href="/admin/business/cases?new=1">Dodaj realizację</a>';
            }
            header('Cache-Control: private, no-store');
            header('Vary: Cookie', false);
            return '<link rel="stylesheet" href="/assets/core/editor-bar.css?v=100"><aside id="rkv-editor-bar" aria-label="Narzędzia redakcji">'.$actions.'<a href="/admin">Przejdź do CMS</a></aside>';
        } catch (\Throwable $e) {
            error_log('CMS editor links unavailable: '.get_class($e));
            return '';
        }
    }
}
