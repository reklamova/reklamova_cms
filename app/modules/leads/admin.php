<?php

declare(strict_types=1);

use Reklamova\Cms\Admin\AdminView;
use Reklamova\Cms\Auth\Csrf;
use Reklamova\Cms\Auth\PermissionManager;
use Reklamova\Cms\Modules\Leads\LeadRepository;
use Reklamova\Cms\Support\Url;

require_once __DIR__ . '/src/LeadRepository.php';

return static function (array $container, PDO $pdo, array $module): array {
    $repo = new LeadRepository($pdo);
    $h = static fn (mixed $value): string => htmlspecialchars((string) $value, ENT_QUOTES);
    $permissions = new PermissionManager($pdo, $container);
    $statuses = [
        'new' => 'Nowy',
        'in_progress' => 'W toku',
        'won' => 'Wygrany',
        'lost' => 'Przegrany',
        'spam' => 'Spam',
        'archived' => 'Archiwum',
    ];

    $inbox = static function (AdminView $view, array $user) use ($repo, $h, $statuses, $permissions, $pdo): void {
        $canManage = $permissions->can($user, 'manage_inquiries');
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && Csrf::verify($_POST['_csrf'] ?? null)) {
            if (!$canManage) {
                $view->render('Zapytania', '<section class="panel error-panel"><h2>Brak uprawnień</h2><p>Możesz czytać zapytania, ale zmiana statusu wymaga dodatkowego uprawnienia.</p></section>', $user);
                return;
            }
            $repo->updateStatus((int) ($_POST['id'] ?? 0), (string) ($_POST['status'] ?? 'new'), (int) $user['id'], (string) ($_POST['note'] ?? ''));
            Url::redirect('/admin/leads');
        }

        $rows = '';
        $query=mb_substr(trim((string)($_GET['q'] ?? '')),0,120);
        $filter=(string)($_GET['status'] ?? '');
        $options='<option value="">Wszystkie statusy</option>';
        foreach ($statuses as $key=>$name) {
            $options.='<option value="'.$key.'"'.($key===$filter?' selected':'').'>'.$h($name).'</option>';
        }
        $leads=$repo->search($query,isset($statuses[$filter])?$filter:'',(int)($_GET['page'] ?? 1));
        foreach ($leads['rows'] as $lead) {
            $detail=($hook=$view->editor('lead_detail')) ? $hook($lead,$user) : '';
            $mail=filter_var($lead['email'],FILTER_VALIDATE_EMAIL) ? '<a href="mailto:'.$h($lead['email']).'">'.$h($lead['email']).'</a>' : $h($lead['email']);
            $number=preg_replace('/[^0-9+]/','',(string)$lead['phone']);
            $phone=$number ? '<a href="tel:'.$number.'">'.$h($lead['phone']).'</a>' : '';
            $source=match(true) {
                str_contains((string)$lead['source'],'legacy')=>'Wcześniejszy formularz',
                str_contains((string)$lead['form_type'],'quote')=>'Wycena',
                str_contains((string)$lead['form_type'],'calculator')=>'Kalkulator',
                $lead['form_type']==='landing'=>'Strona kampanii',
                default=>'Kontakt',
            };
            $statusOptions = '';
            foreach ($statuses as $value => $label) {
                $statusOptions .= '<option value="' . $h($value) . '"' . ((string) $lead['status'] === $value ? ' selected' : '') . '>' . $h($label) . '</option>';
            }
            $statusCell = $canManage
                ? '<form method="post" class="lead-status-form">' . Csrf::field() . '<input type="hidden" name="id" value="' . (int) $lead['id'] . '"><select name="status">' . $statusOptions . '</select><button class="secondary">Zapisz</button><details' . (trim((string) $lead['note']) !== '' ? ' open' : '') . '><summary>Notatka dla siebie</summary><textarea name="note" aria-label="Notatka">' . $h($lead['note']) . '</textarea></details></form>'
                : '<b>' . $h($statuses[(string) $lead['status']] ?? $lead['status']) . '</b><br><small>' . $h($lead['note']) . '</small>';
            $rows .= '<tr' . ($lead['status'] === 'new' ? ' class="is-new"' : '') . '><td>' . \Reklamova\Cms\Admin\AdminView::avatar((string) ($lead['name'] ?: '?')) . '<b>' . $h($lead['name'] ?: 'Bez nazwy') . '</b><br>' . $mail . '<br>' . $phone . '</td>'
                . '<td>' . $h($source) . '</td>'
                . '<td>' . nl2br($h($lead['message'])).$detail . '</td>'
                . '<td>' . $h(date('d.m.Y H:i', strtotime((string) $lead['created_at']) ?: 0)) . '</td>'
                . '<td>' . $statusCell . '</td></tr>';
        }

        $counts=$pdo->query("SELECT COUNT(*) AS all_count,COUNT(CASE WHEN status='new' THEN 1 END) AS new_count FROM cms_leads")->fetch(PDO::FETCH_ASSOC);
        $notice=($hook=$view->editor('lead_notice')) ? $hook() : '';
        $content=($notice ? '<p class="notice" role="status">'.$h($notice).'</p>' : '')
            .'<section class="panel"><p>Nowe: <strong>'.$counts['new_count'].'</strong>, wszystkie: <strong>'.$counts['all_count'].'</strong>'.($query!==''||$filter!=='' ? ', znalezione: <strong>'.$leads['total'].'</strong>' : '').'</p><form method="get" class="rkv-toolbar filters"><label>Szukaj<input type="search" name="q" value="'.$h($query).'" placeholder="Kontakt lub wiadomość"></label><label>Status<select name="status">'.$options.'</select></label><button class="secondary">Szukaj</button></form></section>'
            . '<table class="rkv-stack rkv-inbox"><thead><tr><th>Kontakt</th><th>Źródło</th><th>Wiadomość</th><th>Data</th><th>Status</th></tr></thead><tbody>' . ($rows ?: '<tr><td colspan="5">Brak pasujących zapytań.</td></tr>') . '</tbody></table>';

        foreach ([$leads['page']-1=>'Poprzednia', $leads['page']+1=>'Następna'] as $page=>$caption) {
            if ($page>0 && $page<=$leads['pages']) { $content.='<a class="button secondary" href="?'.$h(http_build_query(['q'=>$query,'status'=>$filter,'page'=>$page])).'">'.$caption.'</a>'; }
        }
        $view->render('Zapytania ofertowe', $content, $user);
    };

    return [
        'editor'=>['unread'=>static fn()=>(int)$pdo->query("SELECT COUNT(*) FROM cms_leads WHERE status='new'")->fetchColumn()],
        'nav' => [
            '/admin/leads' => [
                'label' => 'Zapytania',
                'menu_group' => 'Kontakt',
                'permission' => 'view_leads',
                'visible_in_client_nav' => true,
                'sort_order' => 60,
                'nav_key' => 'leads',
            ],
        ],
        'routes' => ['/admin/leads' => $inbox],
        'route_permissions' => [
            '/admin/leads' => ['GET' => 'view_leads', 'POST' => 'manage_inquiries'],
        ],
    ];
};
