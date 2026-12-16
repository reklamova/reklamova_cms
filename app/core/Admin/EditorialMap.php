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
        return $this->editor;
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
            ['/admin/business/services','business_services','title','slug','/uslugi/','Usługi'],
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
            return '<link rel="stylesheet" href="/assets/core/editor-bar.css?v=090"><aside id="rkv-editor-bar" aria-label="Narzędzia redakcji">'.$actions.'<a href="/admin">Przejdź do CMS</a></aside>';
        } catch (\Throwable $e) {
            error_log('CMS editor links unavailable: '.get_class($e));
            return '';
        }
    }
}
