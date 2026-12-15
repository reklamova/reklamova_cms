<?php

declare(strict_types=1);

use Reklamova\Cms\Admin\AdminView;
use Reklamova\Cms\Auth\Csrf;
use Reklamova\Cms\Modules\Business\BusinessRepository;
use Reklamova\Cms\Support\Url;

require_once __DIR__ . '/src/BusinessRepository.php';

return static function (array $container, PDO $pdo, array $module): array {
    $repo = new BusinessRepository($pdo);
    $h = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES);

    $sections = [
        'services' => [
            'route' => '/admin/business/services',
            'label' => 'Usługi',
            'singular' => 'usługę',
            'title_field' => 'title',
            'columns' => ['title' => 'Nazwa', 'slug' => 'URL', 'status' => 'Status'],
            'fields' => [
                'title' => ['label' => 'Nazwa usługi', 'type' => 'text', 'required' => true],
                'slug' => ['label' => 'Adres podstrony', 'type' => 'text'],
                'summary' => ['label' => 'Krótki opis na liście', 'type' => 'textarea'],
                'description' => ['label' => 'Pełny opis', 'type' => 'textarea'],
                'icon' => ['label' => 'Ikona', 'type' => 'text'],
                'featured_image' => ['label' => 'Zdjęcie główne', 'type' => 'text'],
                'meta_title' => ['label' => 'Tytuł w Google', 'type' => 'text'],
                'meta_description' => ['label' => 'Opis w Google', 'type' => 'textarea'],
                'status' => ['label' => 'Status', 'type' => 'status'],
                'sort_order' => ['label' => 'Kolejność', 'type' => 'number'],
            ],
        ],
        'areas' => [
            'route' => '/admin/business/areas',
            'label' => 'Obszar działania',
            'singular' => 'lokalizację',
            'title_field' => 'name',
            'columns' => ['name' => 'Nazwa', 'region' => 'Region', 'slug' => 'URL', 'status' => 'Status'],
            'fields' => [
                'name' => ['label' => 'Miejscowość / obszar', 'type' => 'text', 'required' => true],
                'slug' => ['label' => 'Adres podstrony', 'type' => 'text'],
                'region' => ['label' => 'Region', 'type' => 'text'],
                'summary' => ['label' => 'Krótki opis lokalny', 'type' => 'textarea'],
                'description' => ['label' => 'Treść lokalnej podstrony', 'type' => 'textarea'],
                'meta_title' => ['label' => 'Tytuł w Google', 'type' => 'text'],
                'meta_description' => ['label' => 'Opis w Google', 'type' => 'textarea'],
                'status' => ['label' => 'Status', 'type' => 'status'],
                'sort_order' => ['label' => 'Kolejność', 'type' => 'number'],
            ],
        ],
        'cases' => [
            'route' => '/admin/business/cases',
            'label' => 'Realizacje',
            'singular' => 'realizację',
            'title_field' => 'title',
            'columns' => ['title' => 'Tytuł', 'client_name' => 'Klient', 'industry' => 'Branża', 'status' => 'Status'],
            'fields' => [
                'title' => ['label' => 'Tytuł realizacji', 'type' => 'text', 'required' => true],
                'slug' => ['label' => 'Adres podstrony', 'type' => 'text'],
                'client_name' => ['label' => 'Klient', 'type' => 'text'],
                'industry' => ['label' => 'Branża', 'type' => 'text'],
                'summary' => ['label' => 'Krótki opis', 'type' => 'textarea'],
                'challenge' => ['label' => 'Wyzwanie', 'type' => 'textarea'],
                'solution' => ['label' => 'Rozwiązanie', 'type' => 'textarea'],
                'result' => ['label' => 'Efekt / rezultat', 'type' => 'textarea'],
                'cover_image' => ['label' => 'Zdjęcie główne', 'type' => 'text'],
                'meta_title' => ['label' => 'Tytuł w Google', 'type' => 'text'],
                'meta_description' => ['label' => 'Opis w Google', 'type' => 'textarea'],
                'status' => ['label' => 'Status', 'type' => 'status'],
                'sort_order' => ['label' => 'Kolejność', 'type' => 'number'],
            ],
        ],
        'testimonials' => [
            'route' => '/admin/business/testimonials',
            'label' => 'Opinie',
            'singular' => 'opinię',
            'title_field' => 'author',
            'columns' => ['author' => 'Autor', 'company' => 'Firma', 'rating' => 'Ocena', 'status' => 'Status'],
            'fields' => [
                'author' => ['label' => 'Autor', 'type' => 'text', 'required' => true],
                'company' => ['label' => 'Firma', 'type' => 'text'],
                'role' => ['label' => 'Stanowisko / opis', 'type' => 'text'],
                'quote' => ['label' => 'Treść opinii', 'type' => 'textarea', 'required' => true],
                'rating' => ['label' => 'Ocena 1-5', 'type' => 'number'],
                'source_url' => ['label' => 'Link źródłowy', 'type' => 'text'],
                'is_featured' => ['label' => 'Wyróżniona opinia', 'type' => 'checkbox'],
                'status' => ['label' => 'Status', 'type' => 'status'],
                'sort_order' => ['label' => 'Kolejność', 'type' => 'number'],
            ],
        ],
        'faqs' => [
            'route' => '/admin/business/faqs',
            'label' => 'Najczęstsze pytania',
            'singular' => 'pytanie',
            'title_field' => 'question',
            'columns' => ['question' => 'Pytanie', 'scope_type' => 'Zakres', 'scope_slug' => 'Adres podstrony', 'status' => 'Status'],
            'fields' => [
                'question' => ['label' => 'Pytanie', 'type' => 'text', 'required' => true],
                'answer' => ['label' => 'Odpowiedź', 'type' => 'textarea', 'required' => true],
                'scope_type' => ['label' => 'Zakres: global/service/area/case', 'type' => 'text'],
                'scope_slug' => ['label' => 'Adres podstrony elementu zakresu', 'type' => 'text'],
                'status' => ['label' => 'Status', 'type' => 'status'],
                'sort_order' => ['label' => 'Kolejność', 'type' => 'number'],
            ],
        ],
        'team' => [
            'route' => '/admin/business/team',
            'label' => 'Zespół',
            'singular' => 'osobę',
            'title_field' => 'name',
            'columns' => ['name' => 'Imię i nazwisko', 'role' => 'Rola', 'status' => 'Status'],
            'fields' => [
                'name' => ['label' => 'Imię i nazwisko', 'type' => 'text', 'required' => true],
                'role' => ['label' => 'Rola', 'type' => 'text'],
                'bio' => ['label' => 'Opis osoby', 'type' => 'textarea'],
                'photo' => ['label' => 'Zdjęcie', 'type' => 'text'],
                'email' => ['label' => 'E-mail', 'type' => 'text'],
                'phone' => ['label' => 'Telefon', 'type' => 'text'],
                'status' => ['label' => 'Status', 'type' => 'status'],
                'sort_order' => ['label' => 'Kolejność', 'type' => 'number'],
            ],
        ],
        'ctas' => [
            'route' => '/admin/business/ctas',
            'label' => 'Przyciski kontaktowe',
            'singular' => 'wezwanie do działania',
            'title_field' => 'name',
            'columns' => ['name' => 'Nazwa', 'placement' => 'Miejsce', 'headline' => 'Nagłówek', 'status' => 'Status'],
            'fields' => [
                'name' => ['label' => 'Nazwa wewnętrzna', 'type' => 'text', 'required' => true],
                'placement' => ['label' => 'Miejsce: global/service/area/case', 'type' => 'text'],
                'headline' => ['label' => 'Nagłówek', 'type' => 'text', 'required' => true],
                'text' => ['label' => 'Tekst', 'type' => 'textarea'],
                'button_label' => ['label' => 'Tekst przycisku', 'type' => 'text'],
                'button_url' => ['label' => 'Adres przycisku', 'type' => 'text'],
                'status' => ['label' => 'Status', 'type' => 'status'],
                'sort_order' => ['label' => 'Kolejność', 'type' => 'number'],
            ],
        ],
    ];

    $tabs = static function (string $active) use ($sections, $h): string {
        $html = '<div class="privacy-tabs business-tabs"><a class="button ' . ($active === 'dashboard' ? '' : 'secondary') . '" href="/admin/business">Przegląd</a>';
        foreach ($sections as $type => $section) {
            $html .= '<a class="button ' . ($active === $type ? '' : 'secondary') . '" href="' . $h($section['route']) . '"' . ($active === $type ? ' aria-current="page"' : '') . '>' . $h($section['label']) . '</a>';
        }

        return $html . '</div>';
    };

    $fieldHtml = static function (string $name, array $field, array $item = []) use ($h): string {
        $value = $item[$name] ?? ($name === 'status' ? 'draft' : ($name === 'sort_order' ? '100' : ''));
        $required = !empty($field['required']) ? ' required' : '';
        $label = $h($field['label']);
        if (in_array($name,['placement','scope_type'],true)) {
            $choices=['global'=>'Cała witryna','service'=>'Usługa','area'=>'Obszar działania','case'=>'Realizacja'];
            if ($value!=='' && !isset($choices[$value])) { $choices[$value]=$value; }
            $html='<label class="field">Miejsce wyświetlania<select name="'.$h($name).'">';
            foreach ($choices as $key=>$text) { $html.='<option value="'.$h($key).'"'.($key===$value?' selected':'').'>'.$h($text).'</option>'; }
            return $html.'</select></label>';
        }
        if ($field['type'] === 'textarea') {
            return '<label class="field field--wide">' . $label . '<textarea name="' . $h($name) . '"' . $required . '>' . $h($value) . '</textarea></label>';
        }
        if ($field['type'] === 'status') {
            return '<label class="field">Status<select name="' . $h($name) . '"><option value="draft"' . ((string) $value === 'draft' ? ' selected' : '') . '>Szkic</option><option value="published"' . ((string) $value === 'published' ? ' selected' : '') . '>Opublikowane</option></select></label>';
        }
        if ($field['type'] === 'checkbox') {
            return '<label class="field field--switch"><input type="checkbox" name="' . $h($name) . '" value="1"' . (!empty($value) ? ' checked' : '') . '> ' . $label . '</label>';
        }

        return '<label class="field">' . $label . '<input type="' . ($field['type'] === 'number' ? 'number' : 'text') . '" name="' . $h($name) . '" value="' . $h($value) . '"' . $required . '></label>';
    };

    $renderSection = static function (AdminView $view, array $user, string $type) use ($repo, $sections, $tabs, $fieldHtml, $h,$pdo,$container): void {
        $section=$sections[$type];
        $id=(int)($_GET['id'] ?? 0);
        $message=isset($_GET['saved']) ? '<p role="status" class="notice">Zmiany zapisane.</p>' : '';
        $failed=false;
        $history=static fn(int $id)=>new \Reklamova\Cms\Admin\EditorialHistory($pdo,'business.'.$type.'.'.$id);
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET')==='POST') {
            try {
                if (!is_string($_POST['_csrf'] ?? null) || !Csrf::verify($_POST['_csrf'])) { throw new \InvalidArgumentException('Sesja wygasła. Odśwież formularz.'); }
                $id=(int)($_POST['id'] ?? 0);
                if ($id && !$repo->find($type,$id)) { throw new \InvalidArgumentException('Ta pozycja już nie istnieje.'); }
                if (($_POST['action'] ?? '')==='delete') {
                    if ($id) { $repo->delete($type,$id); }
                    Url::redirect($section['route']);
                }
                if (trim((string)($_POST[$section['title_field']] ?? ''))==='') { throw new \InvalidArgumentException('Uzupełnij nazwę pozycji.'); }
                $data=$_POST;
                if (isset($section['fields']['slug'])) {
                    $data['slug']=trim((string)($data['slug'] ?? '')) ?: $repo->slugify($data[$section['title_field']]);
                    if (!preg_match('/^[a-z0-9][a-z0-9-]*$/D',$data['slug'])) { throw new \InvalidArgumentException('W adresie użyj małych liter, cyfr i łączników.'); }
                }
                if (($data['action'] ?? '')==='preview' && ($preview=$view->editor('business_preview'))) {
                    $preview($type,$id,$data);
                    return;
                }
                $pdo->beginTransaction();
                $before=$id ? $repo->find($type,$id) : null;
                if ($before) {
                    $snapshot=$view->editor('business_snapshot');
                    $history($id)->remember($before+($snapshot ? $snapshot($type,$before) : []));
                }
                $saved=$repo->save($type,$data,$id ?: null);
                if ($hook=$view->editor('business_save')) { $hook($type,$saved,$data,$before); }
                $pdo->commit();
                Url::redirect($section['route'].'?id='.$saved.'&saved=1');
            } catch (\Throwable $e) {
                if ($pdo->inTransaction()) { $pdo->rollBack(); }
                $failed=true;
                $message='<p class="error" role="alert">'.$h($e instanceof \InvalidArgumentException ? $e->getMessage() : 'Nie zapisano zmian. Sprawdź adres i wymagane pola.').'</p>';
            }
        }
        $edit=$id ? $repo->find($type,$id) : null;
        $mode=$edit || isset($_GET['new']) || $failed;
        $form='';
        if ($mode) {
            $revision=$edit && !$failed ? $history($id)->selected() : null;
            if ($revision) { $message.='<p class="notice">Wczytano poprzednią wersję. Sprawdź ją i zapisz, aby przywrócić.</p>'; }
            $model=$failed ? array_replace($edit ?: [],$_POST) : ($revision ?? ($edit ?: []));
            $form='<section class="panel"><div class="page-editor__head"><h2>'.($edit?'Edytuj':'Dodaj').' '.$h($section['singular']).'</h2><a href="'.$section['route'].'">Wróć do listy</a></div><form method="post" class="privacy-settings-grid" data-content-form>'.Csrf::field();
            if($edit) { $form.='<input type="hidden" name="id" value="'.$id.'">'; }
            $more='';
            foreach($section['fields'] as $name=>$field) {
                if (in_array($name,['slug','meta_title','meta_description','icon'],true)) {
                    $more.=$fieldHtml($name,$field,$model);
                } else { $form.=$fieldHtml($name,$field,$model); }
            }
            if ($extra=$view->editor('business_fields')) { $form.=$extra($type,$model,$failed || $revision!==null); }
            if ($more!=='') { $form.='<details class="field field--wide rkv-more"><summary>Adres i widoczność w Google</summary>'.$more.'</details>'; }
            $form.='<div class="field field--wide"><div class="actions"><button>Zapisz</button>';
            if ($view->editor('business_preview') && in_array($type,['services','cases'],true)) {
                $form.='<button class="secondary" name="action" value="preview" formtarget="_blank">Podgląd zmian</button>';
            }
            $form.='</div></div></form></section>' . ($edit ? $history($id)->links($section['route'].'?id='.$id) : '');
        }
        $rows = '';
        foreach ($repo->all($type) as $item) {
            $rows .= '<tr>';
            foreach ($section['columns'] as $field => $label) {
                $value=$item[$field] ?? '';
                if ($field==='status') { $value=['published'=>'Opublikowano','draft'=>'Szkic','archived'=>'Archiwum'][$value] ?? $value; }
                if (in_array($field,['placement','scope_type'],true)) { $value=['global'=>'Cała witryna','case'=>'Realizacja','area'=>'Obszar','service'=>'Usługa'][$value] ?? $value; }
                $rows .= '<td>' . $h($value) . '</td>';
            }
            $prefix=['cases'=>'/realizacje/','services'=>'/uslugi/','areas'=>'/lokalizacje/'][$type] ?? null;
            $preview=$prefix && $item['status']==='published' ? '<a target="_blank" rel="noopener" class="button secondary" href="'.$prefix.$h($item['slug']).'">Zobacz</a>' : '';
            $rows .= '<td><div class="actions">'.$preview.'<a class="button secondary" href="' . $h($section['route']) . '?id=' . (int) $item['id'] . '">Edytuj</a>'
                . '<form method="post" onsubmit="return confirm(\'Usunąć ten element?\')">' . Csrf::field() . '<input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="' . (int) $item['id'] . '"><button class="secondary">Usuń</button></form></div></td></tr>';
        }

        $head = '<tr>';
        foreach ($section['columns'] as $label) {
            $head .= '<th>' . $h($label) . '</th>';
        }
        $head .= '<th></th></tr>';
        $list = '<section class="panel"><h2>' . $h($section['label']) . '</h2><table><thead>' . $head . '</thead><tbody>' . ($rows ?: '<tr><td colspan="' . (count($section['columns']) + 1) . '">Brak elementów.</td></tr>') . '</tbody></table></section>';

        $start='<div class="actions"><a class="button" href="'.$section['route'].'?new=1">Dodaj '.$h($section['singular']).'</a></div>';
        $view->render($section['label'], ($view->editor('home') ? '' : $tabs($type)).$message.($mode ? $form : $start.$list), $user);
    };

    $dashboard = static function (AdminView $view, array $user) use ($repo, $tabs, $h): void {
        $metrics = [
            'Usługi' => count($repo->all('services')),
            'Lokalizacje' => count($repo->all('areas')),
            'Realizacje' => count($repo->all('cases')),
            'Opinie' => count($repo->all('testimonials')),
            'FAQ' => count($repo->all('faqs')),
            'CTA' => count($repo->all('ctas')),
        ];
        $grid = '<div class="grid">';
        foreach ($metrics as $label => $value) {
            $grid .= '<div class="metric"><span>' . $h($label) . '</span><b>' . (int) $value . '</b></div>';
        }
        $grid .= '</div>';
        $content = $tabs('dashboard') . '<section class="panel system-hero"><div><span class="eyebrow">Treści strony głównej</span><h2>Sekcje i elementy strony firmowej</h2><p>Zarządzaj usługami, lokalnymi podstronami, realizacjami, opiniami, FAQ, zespołem i wezwaniami do działania. To treści, które motyw klienta może wykorzystać na stronie głównej, landing pageach i podstronach SEO.</p></div><a class="button" href="/admin/business/services?new=1">Dodaj usługę</a></section>' . $grid;
        $view->render('Strona główna', $content, $user);
    };

    $routes = [
        '/admin/business' => $dashboard,
    ];
    $routePermissions = [
        '/admin/business' => ['GET' => 'manage_homepage', 'POST' => 'manage_homepage'],
    ];
    foreach (array_keys($sections) as $type) {
        $routes[$sections[$type]['route']] = static fn (AdminView $view, array $user) => $renderSection($view, $user, $type);
        $routePermissions[$sections[$type]['route']] = ['GET' => 'manage_homepage', 'POST' => 'manage_homepage'];
    }

    return [
        'nav' => ['/admin/business' => 'Strona główna'],
        'routes' => $routes,
        'route_permissions' => $routePermissions,
    ];
};
