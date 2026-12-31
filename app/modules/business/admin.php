<?php

declare(strict_types=1);

use Reklamova\Cms\Admin\AdminView;
use Reklamova\Cms\Admin\PhotoGallery;
use Reklamova\Cms\Admin\Thumbnail;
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
            'label' => 'Oferta i usługi',
            'singular' => 'usługę',
            'title_field' => 'title',
            'columns' => ['title' => 'Nazwa', 'slug' => 'Adres', 'status' => 'Status'],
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
            'columns' => ['name' => 'Nazwa', 'region' => 'Region', 'slug' => 'Adres', 'status' => 'Status'],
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
            $choices=['global'=>'Ogólne','service'=>'Usługa','area'=>'Obszar działania','case'=>'Realizacja'];
            if ($value!=='' && !isset($choices[$value])) { $choices[$value]=$value; }
            $html='<label class="field">Miejsce wyświetlania<select name="'.$h($name).'">';
            foreach ($choices as $key=>$text) { $html.='<option value="'.$h($key).'"'.($key===$value?' selected':'').'>'.$h($text).'</option>'; }
            return $html.'</select></label>';
        }
        if ($field['type'] === 'textarea') {
            return '<label class="field field--wide">' . $label . '<textarea name="' . $h($name) . '"' . (in_array($name, ['description', 'challenge', 'solution', 'result', 'answer', 'bio', 'text'], true) ? ' data-links' : '') . $required . '>' . $h($value) . '</textarea></label>';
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
        $collection=$view->editor('collections',[])[$type] ?? null;
        $locations=['service'=>['services','Usługi','title'],'case'=>['cases','Realizacje','title'],'area'=>['areas','Strony lokalne','name']];
        $targets=[];
        $publishedTargets=[];
        $hiddenFields=$view->editor('business_hidden',[])[$type] ?? [];
        foreach ($hiddenFields as $field) { unset($section['fields'][$field]); }
        if ($type==='faqs') {
            foreach ($locations as $scope=>[$source,$caption,$key]) {
                if (in_array($sections[$source]['route'],$view->editor('unused',[]),true)) { continue; }
                foreach ($repo->all($source) as $record) {
                    $published=($record['status'] ?? '')==='published';
                    $targets[$scope][$record['slug']]=$record[$key].($published?'':' (szkic)');
                    if ($published) { $publishedTargets[$scope][$record['slug']]=true; }
                }
            }
        }
        $formatted=$view->editor('business_rich',[])[$type] ?? [];
        if ($type==='services' && $collection) {
            $section['fields']['summary']['label']='Krótki opis na stronie głównej i we wstępie usługi';
            $section['fields']['description']['label']='Opis na stronie oferty i w szczegółach usługi';
            $section['columns']['slug']='Adres podstrony';
        }
        if ($type==='faqs' && $collection) {
            $section['columns']['scope_type']='Miejsce wyświetlania';
            $section['columns']['scope_slug']='Podstrona';
        }
        if ($type==='cases' && $collection) {
            $section['fields']['client_name']['label']='Nazwa klienta do użytku w panelu';
            $section['columns']=['title'=>'Realizacja','industry'=>'Rodzaj realizacji','status'=>'Status'];
            $section['fields']['industry']['label']='Rodzaj realizacji (podpis nad tytułem)';
        }
        $id=(int)($_GET['id'] ?? 0);
        $message=isset($_GET['saved']) ? '<p role="status" class="notice">Zmiany zapisane.</p>' : '';
        $failed=false;
        $history=static fn(int $id)=>new \Reklamova\Cms\Admin\EditorialHistory($pdo,'business.'.$type.'.'.$id);
        $gallery=null;
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET')==='POST' && !($type==='cases' && PhotoGallery::requested())) {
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
                if ($type==='faqs') {
                    $scope=(string)($data['scope_type'] ?? 'global');
                    if ($scope==='global') { $data['scope_slug']=''; }
                    elseif (!isset($targets[$scope][$data['scope_slug'] ?? ''])) {
                        throw new \InvalidArgumentException('Wybierz z listy miejsce wyświetlania pytania.');
                    }
                    $data['scope_type']=$scope;
                }
                foreach ($formatted as $key) {
                    if (isset($data[$key])) {
                        $data[$key]=\Reklamova\Cms\Pages\RichText::formatted((string)$data[$key]);
                        if (!empty($section['fields'][$key]['required']) && trim(strip_tags($data[$key]))==='') {
                            throw new \InvalidArgumentException('Wypełnij pole „'.$section['fields'][$key]['label'].'”.');
                        }
                    }
                }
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
                foreach ($hiddenFields as $field) { $data[$field]=$before[$field] ?? ''; }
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
        if ($type==='cases' && !$failed && !isset($_GET['id']) && !isset($_GET['new'])) {
            $status=static function (int $caseId, bool $visible) use ($repo,$pdo,$history,$view): void {
                $before=$repo->find('cases',$caseId);
                $snapshot=$view->editor('business_snapshot');
                $history($caseId)->remember($before+($snapshot ? $snapshot('cases',$before) : []));
                $pdo->prepare('UPDATE business_case_studies SET status=? WHERE id=?')->execute([$visible ? 'published' : 'draft',$caseId]);
            };
            $gallery=(new PhotoGallery($container,$pdo,$view,$user,[
                'entity'=>'business.case',
                'items'=>static fn(): array=>array_map(static fn(array $case): array=>[
                    'id'=>$case['id'],'title'=>$case['title'],'text'=>$case['industry'] ?: strip_tags((string)$case['summary']),'image'=>$case['cover_image'],
                    'visible'=>$case['status']==='published','edit_url'=>'/admin/business/cases?id='.$case['id'],'url'=>'/realizacje/'.$case['slug'],
                ],$repo->all('cases')),
                'visible'=>$status,
                'delete'=>static fn(int $caseId)=>$repo->delete('cases',$caseId),
                'order'=>static function (array $ids) use ($pdo): void {
                    $query=$pdo->prepare('UPDATE business_case_studies SET sort_order=? WHERE id=?');
                    $pdo->beginTransaction();
                    try {
                        foreach ($ids as $order=>$caseId) { $query->execute([$order+1,$caseId]); }
                        $pdo->commit();
                    } catch (\Throwable $error) { $pdo->rollBack(); throw $error; }
                },
                'add_url'=>'/admin/business/cases?new=1','add_label'=>'Dodaj realizację',
            ]))->handle();
            if ($gallery===null) { return; }
        }
        $edit=$id ? $repo->find($type,$id) : null;
        $mode=$edit || isset($_GET['new']) || $failed;
        $form='';
        $liveUrl='';
        if ($mode) {
            $revision=$edit && !$failed ? $history($id)->selected() : null;
            if ($revision) { $message.='<p class="notice">Wczytano poprzednią wersję. Sprawdź ją i zapisz, aby przywrócić.</p>'; }
            $model=$failed ? array_replace($edit ?: [],$_POST) : ($revision ?? ($edit ?: []));
            $form='<section class="panel"><div class="page-editor__head"><h2>'.($edit?'Edytuj':'Dodaj').' '.$h($section['singular']).'</h2></div><form method="post" class="privacy-settings-grid" data-content-form>'.Csrf::field();
            if($edit) { $form.='<input type="hidden" name="id" value="'.$id.'">'; }
            $more='';
            foreach($section['fields'] as $name=>$field) {
                if ($type==='faqs' && $name==='scope_type') {
                    $scope=$model['scope_type'] ?? 'global';
                    $form.='<label class="field">Miejsce wyświetlania<select name="scope_type" data-scope><option value="global">Pytanie ogólne</option>';
                    foreach ($locations as $scopeId=>[$source,$caption]) {
                        if (isset($targets[$scopeId])) { $form.='<option value="'.$scopeId.'"'.($scopeId===$scope?' selected':'').'>'.$caption.'</option>'; }
                    }
                    $form.='</select></label><label class="field">Wybierz podstronę<select name="scope_slug" data-targets="'.$h(json_encode($targets,JSON_UNESCAPED_UNICODE)).'"><option value="">Wybierz…</option>';
                    foreach ($targets[$scope] ?? [] as $slug=>$title) { $form.='<option value="'.$h($slug).'"'.(($model['scope_slug']??'')===$slug?' selected':'').'>'.$h($title).'</option>'; }
                    $form.='</select></label>';
                    continue;
                }
                if ($name==='scope_slug') { continue; }
                if (in_array($name,$formatted,true)) {
                    $form.=str_replace(['<textarea ',' data-links'],['<textarea data-rich-field ',''],$fieldHtml($name,$field,$model));
                    continue;
                }
                if (in_array($name,['slug','meta_title','meta_description','icon'],true)) {
                    $more.=$fieldHtml($name,$field,$model);
                } else { $form.=$fieldHtml($name,$field,$model); }
            }
            if ($extra=$view->editor('business_fields')) { $form.=$extra($type,$model,$failed || $revision!==null); }
            if ($more!=='') { $form.='<details class="field field--wide rkv-more"><summary>Wygląd w Google i adres strony</summary>'.$more.'</details>'; }
            $form.='<div class="field field--wide"><div class="actions"><button>Zapisz zmiany</button>';
            if ($view->editor('business_preview') && in_array($type,$view->editor('business_previews',['services','cases']),true)) {
                $form.='<button class="secondary" name="action" value="preview" formtarget="_blank"'.($type==='faqs'?' formaction="/admin/business/faqs#pytania"':'').'>Podgląd zmian</button>';
            }
            $prefix=['cases'=>'/realizacje/','services'=>'/uslugi/','areas'=>'/lokalizacje/'][$type] ?? null;
            $form.='<a class="button secondary" href="'.$section['route'].'">Anuluj</a>';
            if (($edit['status'] ?? '')==='published') {
                if ($prefix) { $liveUrl=$prefix.$edit['slug']; }
                if ($type==='faqs' && $collection) {
                    $scope=$edit['scope_type'];
                    if ($scope==='global') { $liveUrl='/#pytania'; }
                    elseif (isset($publishedTargets[$scope][$edit['scope_slug']])) {
                        $liveUrl=['case'=>'/realizacje/','service'=>'/uslugi/','area'=>'/lokalizacje/'][$scope].$edit['scope_slug'].'#pytania';
                    }
                }
                if (!$collection && $liveUrl!=='') {
                    $form.='<a class="button secondary" target="_blank" rel="noopener" href="'.$h($liveUrl).'">Zobacz tę podstronę</a>';
                }
            }
            $form.='</div></div></form></section>' . ($edit ? $history($id)->links($section['route'].'?id='.$id) : '');
        }
        $rows = '';
        foreach ($repo->all($type) as $item) {
            $rows .= '<tr>';
            if ($type==='cases' || $type==='services') {
                $image=$item[$type==='cases'?'cover_image':'featured_image'] ?? '';
                $rows.='<td>'.(preg_match('~^/(uploads|assets)/~',$image) ? '<img class="rkv-small-photo" loading="lazy" src="'.$h(Thumbnail::url($image)).'" alt="">' : '—').'</td>';
            }
            foreach ($section['columns'] as $field => $label) {
                $value=$item[$field] ?? '';
                if ($field==='scope_slug') { $value=$targets[$item['scope_type']][$value] ?? ($value===''?'—':'Nieopublikowana strona'); }
                if ($field==='status') { $value=['published'=>'Opublikowano','draft'=>'Szkic','archived'=>'Archiwum'][$value] ?? $value; }
                if (in_array($field,['placement','scope_type'],true)) { $value=['global'=>($type==='faqs' && $collection?'Strona główna i usługi':'Cała witryna'),'case'=>'Realizacja','area'=>'Obszar','service'=>'Usługa'][$value] ?? $value; }
                $rows .= '<td>' . $h($value) . '</td>';
            }
            $prefix=['cases'=>'/realizacje/','services'=>'/uslugi/','areas'=>'/lokalizacje/'][$type] ?? null;
            $preview=$prefix && $item['status']==='published' ? '<a target="_blank" rel="noopener" class="button secondary" href="'.$prefix.$h($item['slug']).'">Zobacz</a>' : '';
            $rows .= '<td><div class="actions">'.$preview.'<a class="button secondary" href="' . $h($section['route']) . '?id=' . (int) $item['id'] . '">Edytuj</a>'
                . '<form method="post" onsubmit="return confirm(\'Usunąć ten element?\')">' . Csrf::field() . '<input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="' . (int) $item['id'] . '"><button class="secondary">Usuń</button></form></div></td></tr>';
        }

        $head = '<tr>'.(in_array($type,['cases','services'],true)?'<th>Zdjęcie</th>':'');
        foreach ($section['columns'] as $label) {
            $head .= '<th>' . $h($label) . '</th>';
        }
        $head .= '<th></th></tr>';
        $list = '<section class="panel"><table class="rkv-stack"><thead>' . $head . '</thead><tbody>' . ($rows ?: '<tr><td colspan="' . (count($section['columns']) + 1) . '">Brak elementów.</td></tr>') . '</tbody></table></section>';

        $info=[
            'services'=>'Opis i zdjęcia usługi w ofercie oraz na jej własnej podstronie.',
            'cases'=>'Zdjęcia i opis projektu w portfolio. Wybrane realizacje zobaczysz również na stronie głównej.',
            'faqs'=>'Pytania ogólne pojawiają się na stronie głównej i przy usługach. Możesz też wybrać konkretną podstronę.',
            'areas'=>'Treści podstron dla wybranych miejscowości.',
            'team'=>'Sylwetki pracowników w sekcji zespołu.',
            'testimonials'=>'Wypowiedzi klientów w sekcji opinii.',
            'ctas'=>'Przyciski kontaktu w wybranych sekcjach.',
        ];
        $start='<section class="system-hero"><div><p>'.$h($info[$type] ?? '').'</p></div><a class="button" href="'.$section['route'].'?new=1">Dodaj '.$h($section['singular']).'</a></section>';
        $intro='';
        if ($type==='services' && $collection) { $intro.='<p class="rkv-hint">Pytania do usługi przypiszesz w sekcji <a href="/admin/business/faqs">Najczęstsze pytania</a>. <a href="'.$h($view->editor('menu_editor')).'#przyciski">Zmień wspólny przycisk wyceny</a>.</p>'; }
        if ($type==='cases' && $collection) {
            $intro.='<p class="rkv-hint">Przycisk wyceny na końcu opisu jest wspólny dla wszystkich realizacji. <a href="'.$h($view->editor('menu_editor')).'#przyciski">Edytuj tekst przycisku</a>.</p>';
        }
        $tabsHtml=$view->editor('home') ? '' : $tabs($type);
        if ($collection) {
            [$name,$listName,$settingsUrl,$settingsLabel,$publicUrl]=$collection;
            $destination=$mode ? $liveUrl : $publicUrl;
            $link=$destination!=='' ? '<a href="'.$h($destination).'" target="_blank" rel="noopener">Zobacz tę podstronę</a>' : '';
            $tabsHtml='<nav class="actions rkv-tabs" aria-label="'.$h($name).'"><a class="button" aria-current="page" href="'.$section['route'].'">'.$h($listName).'</a><a class="button secondary" href="'.$h($settingsUrl).'">'.$h($settingsLabel).'</a>'.$link.'</nav>';
        }
        $view->render($collection[0] ?? $section['label'], $tabsHtml.$intro.$message.($mode ? $form : ($gallery ?? $start.$list)), $user);
    };

    $dashboard = static function (AdminView $view, array $user) use ($repo, $tabs, $h): void {
        $metrics = [
            'Oferta i usługi' => count($repo->all('services')),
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
        $content = $tabs('dashboard') . '<section class="panel system-hero"><div><p>Wybierz rodzaj treści z zakładek powyżej.</p></div><a class="button" href="/admin/business/services?new=1">Dodaj usługę</a></section>' . $grid;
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
