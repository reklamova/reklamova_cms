<?php

declare(strict_types=1);

namespace Reklamova\Cms\Modules;

use PDO;
use Reklamova\Cms\Content\ContentRegistry;
use Reklamova\Cms\Support\Config;

final class ModuleManager
{
    public function __construct(private array $container)
    {
    }

    public function discover(): array
    {
        $modules = [];
        foreach (glob($this->container['app_path'] . '/modules/*/module.json') ?: [] as $manifestPath) {
            $manifest = json_decode((string) file_get_contents($manifestPath), true) ?: [];
            if (isset($manifest['slug'])) {
                $manifest['_manifest'] = $manifestPath;
                $modules[$manifest['slug']] = $this->withDefaults($manifest);
            }
        }

        foreach (glob($this->container['app_path'] . '/modules/custom/*/module.json') ?: [] as $manifestPath) {
            $manifest = json_decode((string) file_get_contents($manifestPath), true) ?: [];
            if (isset($manifest['slug'])) {
                $manifest['source'] = 'custom';
                $manifest['_manifest'] = $manifestPath;
                $modules[$manifest['slug']] = $this->withDefaults($manifest);
            }
        }

        return $modules;
    }

    public function activeModules(?PDO $pdo = null): array
    {
        $modules = $this->discover();
        if ($pdo) {
            $this->syncDiscoveredModules($pdo, $modules);
        }
        $configured = $this->configuredModules();
        $state = $pdo ? $this->moduleState($pdo) : [];
        $placements = $this->modulePlacements();
        $active = [];

        foreach ($modules as $slug => $module) {
            $enabled = in_array($slug, $configured, true);
            if (isset($state[$slug])) {
                $enabled = !empty($state[$slug]['enabled']);
                if (!$enabled && in_array($slug, $configured, true) && empty($state[$slug]['disabled_at'])) {
                    $enabled = true;
                }
                $module = $this->mergeDatabaseState($module, $state[$slug]);
            } else {
                $enabled = $enabled || !empty($module['enabled_by_default']) || !empty($module['enabled']);
            }

            if ($enabled) {
                $module['enabled'] = true;
                $module['_path'] = dirname((string) ($module['_manifest'] ?? $this->manifestPath($slug, (string) ($module['source'] ?? 'official'))));
                $module = $this->withPlacementMetadata($slug, $module, $placements);
                $active[$slug] = $module;
            }
        }

        return $active;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function modulesWithState(PDO $pdo): array
    {
        $modules = $this->discover();
        $this->syncDiscoveredModules($pdo, $modules);
        $rows = [];
        try {
            foreach ($pdo->query('SELECT * FROM cms_modules ORDER BY sort_order ASC, source ASC, name ASC, slug ASC')->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $slug = (string) ($row['slug'] ?? '');
                $rows[$slug] = $this->mergeDatabaseState($modules[$slug] ?? [], $row);
            }
        } catch (\Throwable) {
            return $modules;
        }

        foreach ($modules as $slug => $module) {
            $rows[$slug] ??= $module;
        }

        return $rows;
    }

    public function setEnabled(PDO $pdo, string $slug, bool $enabled): void
    {
        $modules = $this->discover();
        $module = $modules[$slug] ?? null;
        if (!$module) {
            throw new \RuntimeException('Nie znaleziono modułu: ' . $slug);
        }

        if (!$enabled && !empty($module['locked'])) {
            throw new \RuntimeException('Tego modułu nie można wyłączyć z panelu.');
        }

        $this->syncDiscoveredModules($pdo, $modules);
        $statement = $pdo->prepare('UPDATE cms_modules SET enabled = ?, enabled_at = IF(? = 1, CURRENT_TIMESTAMP, enabled_at), disabled_at = IF(? = 0, CURRENT_TIMESTAMP, disabled_at), updated_at = CURRENT_TIMESTAMP WHERE slug = ?');
        $statement->execute([$enabled ? 1 : 0, $enabled ? 1 : 0, $enabled ? 1 : 0, $slug]);
    }

    /**
     * @param array<string, mixed> $policy
     * @return array<string, mixed>
     */
    public function applyCentralPolicy(PDO $pdo, array $policy): array
    {
        $modules = $this->discover();
        $this->syncDiscoveredModules($pdo, $modules);
        $requested = $policy['modules'] ?? [];
        if (!is_array($requested)) {
            return ['applied' => [], 'skipped' => ['invalid_policy']];
        }

        $applied = [];
        $skipped = [];
        foreach ($requested as $slug => $enabled) {
            $slug = (string) $slug;
            if (!isset($modules[$slug])) {
                $skipped[$slug] = 'unknown_module';
                continue;
            }

            if (!(bool) $enabled && !empty($modules[$slug]['locked'])) {
                $skipped[$slug] = 'locked_module';
                continue;
            }

            try {
                $this->setEnabled($pdo, $slug, (bool) $enabled);
                $applied[$slug] = (bool) $enabled;
            } catch (\Throwable $exception) {
                $skipped[$slug] = $exception->getMessage();
            }
        }

        return [
            'policy_updated_at' => (string) ($policy['updated_at'] ?? ''),
            'applied' => $applied,
            'skipped' => $skipped,
        ];
    }

    public function adminExtensions(PDO $pdo): array
    {
        $extensions = ['nav' => [], 'routes' => [], 'route_permissions' => []];
        $registry = new ContentRegistry();

        foreach ($this->activeModules($pdo) as $slug => $module) {
            if (isset($module['visible_in_admin_nav']) && !(bool) $module['visible_in_admin_nav']) {
                continue;
            }
            $path = ($module['_path'] ?? '') . '/admin.php';
            if (!is_file($path)) {
                continue;
            }

            $factory = require $path;
            if (!is_callable($factory)) {
                continue;
            }

            $extension = $factory($this->container, $pdo, $module);
            // Modules may describe public routes and supply controls for the shared editors.
            if (is_array($extension['editor'] ?? null)) {
                $extensions['editor'] = array_replace($extensions['editor'] ?? [], $extension['editor']);
            }
            $nav = $this->normalizeNavigation($slug, $module, $extension['nav'] ?? [], $registry);
            $routes = $extension['routes'] ?? [];
            $extensions['nav'] = array_merge($extensions['nav'], $nav);
            $extensions['routes'] = array_merge($extensions['routes'], $routes);
            $extensions['route_permissions'] = array_merge(
                $extensions['route_permissions'],
                $this->normalizeRoutePermissions($slug, $module, $routes, $extension['route_permissions'] ?? [], $nav, $registry)
            );
        }

        $extensions['nav'] = $this->deduplicateNavigation($extensions['nav']);
        uasort($extensions['nav'], static fn (array $a, array $b): int => ((int) ($a['sort_order'] ?? 500)) <=> ((int) ($b['sort_order'] ?? 500)));

        return $extensions;
    }

    public function publicExtensions(PDO $pdo): array
    {
        $extensions = [
            'routes' => [],
            'fallbacks' => [],
            'head' => [],
            'body_start' => [],
            'body_end' => [],
            'footer_links' => [],
        ];
        $customFallbacks = [];
        $officialFallbacks = [];

        foreach ($this->activeModules($pdo) as $module) {
            $path = ($module['_path'] ?? '') . '/public.php';
            if (!is_file($path)) {
                continue;
            }

            $factory = require $path;
            if (!is_callable($factory)) {
                continue;
            }

            $extension = $factory($this->container, $pdo, $module);
            $extensions['routes'] = array_merge($extensions['routes'], $extension['routes'] ?? []);
            if (($module['source'] ?? 'official') === 'custom') {
                $customFallbacks = array_merge($customFallbacks, $extension['fallbacks'] ?? []);
            } else {
                $officialFallbacks = array_merge($officialFallbacks, $extension['fallbacks'] ?? []);
            }
            $extensions['head'] = array_merge($extensions['head'], $extension['head'] ?? []);
            $extensions['body_start'] = array_merge($extensions['body_start'], $extension['body_start'] ?? []);
            $extensions['body_end'] = array_merge($extensions['body_end'], $extension['body_end'] ?? []);
            $extensions['footer_links'] = array_merge($extensions['footer_links'], $extension['footer_links'] ?? []);
        }

        $extensions['fallbacks'] = array_merge($customFallbacks, $officialFallbacks);

        return $extensions;
    }

    private function configuredModules(): array
    {
        $configured = $this->container['active_modules'] ?? [];
        if (!is_array($configured)) {
            $configured = [];
        }

        return array_values(array_unique(array_map('strval', $configured)));
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function moduleState(PDO $pdo): array
    {
        $rows = [];
        try {
            foreach ($pdo->query('SELECT * FROM cms_modules')->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $slug = (string) ($row['slug'] ?? '');
                if ($slug !== '') {
                    $rows[$slug] = $row;
                }
            }
        } catch (\Throwable) {
            return [];
        }

        return $rows;
    }

    /**
     * @param array<string, array<string, mixed>> $modules
     */
    private function syncDiscoveredModules(PDO $pdo, array $modules): void
    {
        try {
            $statement = $pdo->prepare(
                'INSERT INTO cms_modules (slug, name, description, version, source, enabled, locked, system, visible_in_client_nav, visible_in_admin_nav, client_manageable, requires_json, permissions_json, menu_group, menu_label, sort_order, settings_json, installed_at, enabled_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP, IF(? = 1, CURRENT_TIMESTAMP, NULL))
                 ON DUPLICATE KEY UPDATE
                    name = COALESCE(NULLIF(name, ""), VALUES(name)),
                    description = VALUES(description),
                    version = VALUES(version),
                    source = VALUES(source),
                    locked = GREATEST(locked, VALUES(locked)),
                    system = GREATEST(system, VALUES(system)),
                    visible_in_client_nav = VALUES(visible_in_client_nav),
                    visible_in_admin_nav = VALUES(visible_in_admin_nav),
                    client_manageable = VALUES(client_manageable),
                    requires_json = VALUES(requires_json),
                    permissions_json = VALUES(permissions_json),
                    menu_group = VALUES(menu_group),
                    menu_label = VALUES(menu_label),
                    sort_order = IF(sort_order IS NULL OR sort_order = 500, VALUES(sort_order), sort_order),
                    updated_at = CURRENT_TIMESTAMP'
            );
            foreach ($modules as $slug => $module) {
                $enabled = !empty($module['enabled_by_default']) ? 1 : 0;
                $settings = [
                    'description' => $module['description'] ?? '',
                    'requires' => $module['requires'] ?? [],
                    'system' => (bool) ($module['system'] ?? false),
                ];
                $permissions = $module['permissions'] ?? [$this->defaultPermissionForSlug($slug)];
                $statement->execute([
                    $slug,
                    (string) ($module['name'] ?? $slug),
                    (string) ($module['description'] ?? ''),
                    (string) ($module['version'] ?? '0.1.0'),
                    (string) ($module['source'] ?? 'official'),
                    $enabled,
                    !empty($module['locked']) ? 1 : 0,
                    !empty($module['system']) ? 1 : 0,
                    !empty($module['visible_in_client_nav']) ? 1 : 0,
                    array_key_exists('visible_in_admin_nav', $module) ? (int) (bool) $module['visible_in_admin_nav'] : 1,
                    !empty($module['client_manageable']) ? 1 : 0,
                    json_encode($module['requires'] ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    json_encode(is_array($permissions) ? array_values($permissions) : [(string) $permissions], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    (string) ($module['menu_group'] ?? $this->defaultMenuGroupForSlug($slug)),
                    (string) ($module['menu_label'] ?? $module['name'] ?? $slug),
                    (int) ($module['sort_order'] ?? 500),
                    json_encode($settings, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    $enabled,
                ]);
            }
        } catch (\Throwable) {
            return;
        }
    }

    /**
     * @param array<string, mixed> $manifest
     * @return array<string, mixed>
     */
    private function withDefaults(array $manifest): array
    {
        $slug = (string) ($manifest['slug'] ?? '');
        $system = in_array($slug, ['auth', 'pages', 'media', 'settings', 'updates', 'health', 'modules', 'themes'], true);
        $manifest['name'] ??= ucwords(str_replace(['-', '_'], ' ', $slug));
        $manifest['source'] ??= !empty($manifest['core']) || $system ? 'core' : 'official';
        $manifest['system'] ??= $system;
        $manifest['locked'] ??= $system || !empty($manifest['system']);
        $manifest['visible_in_client_nav'] ??= false;
        $manifest['visible_in_admin_nav'] ??= true;
        $manifest['client_manageable'] ??= false;
        $manifest['requires'] ??= [];
        $manifest['permissions'] ??= [$this->defaultPermissionForSlug($slug)];
        $manifest['menu_group'] ??= $this->defaultMenuGroupForSlug($slug);
        $manifest['menu_label'] ??= $manifest['name'];
        $manifest['sort_order'] ??= $this->defaultSortOrderForSlug($slug);

        return $manifest;
    }

    /**
     * @param array<string, mixed> $module
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function mergeDatabaseState(array $module, array $row): array
    {
        $merged = array_merge($module, $row);
        foreach (['settings_json' => 'settings', 'requires_json' => 'requires', 'permissions_json' => 'permissions'] as $column => $key) {
            if (!isset($row[$column]) || (string) $row[$column] === '') {
                continue;
            }
            $decoded = json_decode((string) $row[$column], true);
            if (is_array($decoded)) {
                $merged[$key] = $decoded;
            }
        }

        foreach (['enabled', 'locked', 'system', 'visible_in_client_nav', 'visible_in_admin_nav', 'client_manageable'] as $flag) {
            if (array_key_exists($flag, $merged)) {
                $merged[$flag] = (bool) $merged[$flag];
            }
        }

        return $this->withDefaults($merged);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function modulePlacements(): array
    {
        $placements = [];
        $configPath = (string) ($this->container['config_path'] ?? '') . '/placements.php';
        if (is_file($configPath)) {
            $local = require $configPath;
            if (is_array($local)) {
                $placements = $local;
            }
        }

        $theme = (string) (new Config($this->container))->get('app', 'active_theme', 'client-default');
        $themeManifest = (string) ($this->container['app_path'] ?? '') . '/themes/' . basename($theme) . '/theme.json';
        if (is_file($themeManifest)) {
            $manifest = json_decode((string) file_get_contents($themeManifest), true) ?: [];
            if (isset($manifest['placements']) && is_array($manifest['placements'])) {
                $placements = array_replace_recursive($manifest['placements'], $placements);
            }
        }

        return array_filter($placements, static fn (mixed $placement): bool => is_array($placement));
    }

    /**
     * @param array<string, mixed> $module
     * @param array<string, array<string, mixed>> $placements
     * @return array<string, mixed>
     */
    private function withPlacementMetadata(string $slug, array $module, array $placements): array
    {
        $placementKey = (string) ($module['placement_key'] ?? ($slug === 'trust' ? 'trust_center' : $slug));
        $placement = $placements[$placementKey] ?? $placements[$slug] ?? [];
        $requiresPlacement = !empty($module['requires_theme_placement']);
        $hasPlacement = !empty($placement['enabled']);
        $forceVisible = !empty($module['force_client_visible']) || !empty($placement['force_visible']) || !empty($placement['force_client_visible']);

        $module['placement_key'] = $placementKey;
        $module['placement'] = is_array($placement) ? $placement : [];
        $module['has_theme_placement'] = $hasPlacement;
        $module['force_client_visible'] = $forceVisible;
        $module['is_orphaned'] = $requiresPlacement && !$hasPlacement && !$forceVisible;

        if (!empty($module['is_orphaned'])) {
            $module['visible_in_client_nav'] = false;
            $module['client_manageable'] = false;
        }

        return $module;
    }

    /**
     * @param array<string, mixed> $module
     * @param array<string, mixed> $nav
     * @return array<string, array<string, mixed>>
     */
    private function normalizeNavigation(string $slug, array $module, array $nav, ContentRegistry $registry): array
    {
        $items = [];
        $index = 0;
        foreach ($nav as $href => $item) {
            $data = $registry->normalizeMenuItem((string) $href, $module, $item);
            $items[(string) $href] = [
                'label' => (string) ($data['label'] ?? $module['menu_label'] ?? $module['name'] ?? $slug),
                'permission' => (string) ($data['permission'] ?? ($module['permissions'][0] ?? $this->defaultPermissionForSlug($slug))),
                'module' => $slug,
                'menu_group' => (string) ($data['menu_group'] ?? $module['menu_group'] ?? $this->defaultMenuGroupForSlug($slug)),
                'sort_order' => (int) ($data['sort_order'] ?? $module['sort_order'] ?? 500) + $index,
                'visible_in_client_nav' => (bool) ($data['visible_in_client_nav'] ?? $module['visible_in_client_nav'] ?? false),
                'visible_in_admin_nav' => (bool) ($data['visible_in_admin_nav'] ?? $module['visible_in_admin_nav'] ?? true),
                'client_manageable' => (bool) ($data['client_manageable'] ?? $module['client_manageable'] ?? false),
                'description' => (string) ($data['public_description'] ?? $module['description'] ?? ''),
                'where_it_appears' => (string) ($data['where_it_appears'] ?? ''),
                'icon' => (string) ($data['icon'] ?? ''),
                'nav_key' => (string) ($data['nav_key'] ?? $href),
                'module_source' => (string) ($data['module_source'] ?? ($module['source'] ?? 'official')),
                'is_site_specific' => (bool) ($data['is_site_specific'] ?? (($module['source'] ?? '') === 'custom')),
                'internal_only' => (bool) ($data['internal_only'] ?? false),
                'requires_theme_placement' => (bool) ($module['requires_theme_placement'] ?? false),
                'has_theme_placement' => (bool) ($module['has_theme_placement'] ?? false),
                'force_client_visible' => (bool) ($module['force_client_visible'] ?? false),
                'is_orphaned' => (bool) ($module['is_orphaned'] ?? false),
                'placement_key' => (string) ($module['placement_key'] ?? ''),
            ];
            $index++;
        }

        return $items;
    }

    /**
     * @param array<string, callable> $routes
     * @param array<string, mixed> $explicit
     * @param array<string, array<string, mixed>> $nav
     * @return array<string, array<string, mixed>>
     */
    private function normalizeRoutePermissions(string $slug, array $module, array $routes, array $explicit, array $nav, ContentRegistry $registry): array
    {
        $permissions = [];
        foreach ($routes as $path => $_handler) {
            $path = (string) $path;
            $routeConfig = $explicit[$path] ?? [];
            $fallback = (string) ($nav[$path]['permission'] ?? '');
            if ($fallback === '') {
                $record = $registry->recordForRoute($path, $slug);
                $fallback = (string) ($record['required_permission'] ?? ($module['permissions'][0] ?? $this->defaultPermissionForSlug($slug)));
            }

            $meta = [
                'GET' => $fallback,
                'POST' => $fallback,
                'module' => $slug,
                'requires_theme_placement' => (bool) ($module['requires_theme_placement'] ?? false),
                'has_theme_placement' => (bool) ($module['has_theme_placement'] ?? false),
                'force_client_visible' => (bool) ($module['force_client_visible'] ?? false),
                'is_orphaned' => (bool) ($module['is_orphaned'] ?? false),
            ];

            if (is_string($routeConfig)) {
                $meta['GET'] = $routeConfig;
                $meta['POST'] = $routeConfig;
            } elseif (is_array($routeConfig)) {
                $default = (string) ($routeConfig['permission'] ?? $routeConfig['default'] ?? '');
                if ($default !== '') {
                    $meta['GET'] = $default;
                    $meta['POST'] = $default;
                }
                foreach (['GET', 'POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
                    $value = $routeConfig[$method] ?? $routeConfig[strtolower($method)] ?? null;
                    if (is_string($value) && $value !== '') {
                        $meta[$method] = $value;
                    }
                }
            }

            $permissions[$path] = $meta;
        }

        return $permissions;
    }

    /**
     * @param array<string, array<string, mixed>> $nav
     * @return array<string, array<string, mixed>>
     */
    private function deduplicateNavigation(array $nav): array
    {
        $byKey = [];
        foreach ($nav as $href => $item) {
            $key = (string) ($item['nav_key'] ?? $href);
            if (!isset($byKey[$key]) || $this->menuItemPriority($item) > $this->menuItemPriority($byKey[$key])) {
                $item['href'] = (string) ($item['href'] ?? $href);
                $byKey[$key] = $item;
            }
        }

        $deduplicated = [];
        foreach ($byKey as $item) {
            $deduplicated[(string) ($item['href'] ?? '#')] = $item;
        }

        return $deduplicated;
    }

    /**
     * @param array<string, mixed> $item
     */
    private function menuItemPriority(array $item): int
    {
        $priority = 10;
        if (!empty($item['is_site_specific'])) {
            $priority += 20;
        }
        if (($item['module_source'] ?? '') === 'custom') {
            $priority += 20;
        }
        if (!empty($item['visible_in_client_nav'])) {
            $priority += 5;
        }

        return $priority;
    }

    private function defaultPermissionForSlug(string $slug): string
    {
        return match ($slug) {
            'catalog' => 'manage_products',
            'knowledge' => 'manage_blog',
            'business' => 'manage_homepage',
            'leads' => 'view_leads',
            'forms' => 'manage_forms',
            'media' => 'manage_media',
            'landing' => 'manage_campaign_pages',
            'trust' => 'manage_reviews_trust',
            'privacy' => 'manage_privacy_basic',
            'updates' => 'manage_updates',
            'themes' => 'manage_theme',
            'modules' => 'manage_modules',
            'health' => 'view_system_health',
            default => 'manage_pages',
        };
    }

    private function defaultMenuGroupForSlug(string $slug): string
    {
        $labels = [
            'catalog' => 'Oferta',
            'leads' => 'Kontakt',
            'forms' => 'Kontakt',
            'settings' => 'Ustawienia',
            'updates' => 'Reklamova',
            'themes' => 'Reklamova',
            'modules' => 'Reklamova',
            'health' => 'Reklamova',
            'seo' => 'Reklamova',
        ];
        if (isset($labels[$slug])) {
            return $labels[$slug];
        }
        if (in_array($slug, ['landing', 'privacy', 'trust'], true)) {
            return 'Marketing';
        }

        return 'Treści';
    }

    private function defaultSortOrderForSlug(string $slug): int
    {
        return match ($slug) {
            'pages' => 20,
            'media' => 30,
            'business' => 40,
            'knowledge' => 50,
            'leads', 'forms' => 60,
            'catalog' => 100,
            'landing' => 160,
            'trust' => 170,
            'privacy' => 180,
            'modules' => 880,
            'themes' => 890,
            'updates' => 900,
            'health' => 920,
            default => 500,
        };
    }

    private function manifestPath(string $slug, string $source): string
    {
        if ($source === 'custom') {
            return $this->container['app_path'] . '/modules/custom/' . $slug . '/module.json';
        }

        return $this->container['app_path'] . '/modules/' . $slug . '/module.json';
    }
}
