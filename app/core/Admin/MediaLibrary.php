<?php
declare(strict_types=1);

namespace Reklamova\Cms\Admin;

use PDO;
use Reklamova\Cms\Auth\Csrf;
use Reklamova\Cms\Support\Url;

final class MediaLibrary
{
    private const FORMATS = ['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp','image/gif'=>'gif','image/avif'=>'avif','application/pdf'=>'pdf'];
    public function __construct(private PDO $pdo, private string $public, private AdminView $view, private \Reklamova\Cms\Logging\ActivityLogger $activity, private int $limit) {}

    private static function h(mixed $value): string
    {
        return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function upload(array $file): array
    {
        $temp = $file['tmp_name'] ?? '';
        if (($file['error'] ?? null)!==UPLOAD_ERR_OK || !is_string($temp) || !is_uploaded_file($temp) || filesize($temp)>$this->limit) {
            throw new \InvalidArgumentException('Nie udało się przesłać pliku. Sprawdź jego wielkość.');
        }
        if (class_exists(\Reklamova\Cms\Media\MediaUploadPolicy::class)) {
            try {
                (new \Reklamova\Cms\Media\MediaUploadPolicy($this->limit))->validate($file);
            } catch (\RuntimeException $error) {
                throw new \InvalidArgumentException($error->getMessage());
            }
        }
        $type = (new \finfo(FILEINFO_MIME_TYPE))->file($temp);
        $extension = self::FORMATS[$type] ?? null;
        $name = mb_substr(basename((string)$file['name']),0,240);
        if (!$extension || !in_array(strtolower(pathinfo($name,PATHINFO_EXTENSION)), $extension==='jpg' ? ['jpg','jpeg'] : [$extension], true)) {
            throw new \InvalidArgumentException('Użyj zdjęcia JPG, PNG, GIF, AVIF, WebP lub dokumentu PDF.');
        }
        if ($extension!=='pdf') {
            $info = @getimagesize($temp);
            if (!$info || ($info['mime'] ?? '')!==$type || $info[0]*$info[1]>50000000) {
                throw new \InvalidArgumentException('Zdjęcie jest uszkodzone albo przekracza 50 megapikseli.');
            }
        }
        $dir = '/uploads/'.date('Y/m');
        $path = $dir.'/'.bin2hex(random_bytes(12)).'.'.$extension;
        if (!is_dir($this->public.$dir) && !mkdir($this->public.$dir,0755,true) && !is_dir($this->public.$dir)) {
            throw new \RuntimeException('Storage unavailable');
        }
        if (!move_uploaded_file($temp,$this->public.$path)) { throw new \RuntimeException('Upload failed'); }
        $bytes=filesize($this->public.$path);
        try {
            $this->pdo->prepare('INSERT INTO cms_media (filename,path,mime_type,size) VALUES (?,?,?,?)')->execute([$name,$path,$type,$bytes]);
        } catch (\Throwable $e) {
            unlink($this->public.$path);
            throw $e;
        }
        return ['id'=>(int)$this->pdo->lastInsertId(),'filename'=>$name,'path'=>$path,'mime_type'=>$type,'size'=>$bytes,'alt'=>''];
    }

    /** Największy plik, jaki przyjmą ustawienia CMS i serwera. */
    public static function limit(array $container): int
    {
        $limit = (int)(new \Reklamova\Cms\Support\Config($container))->get('app','media_max_upload_bytes',class_exists(\Reklamova\Cms\Media\MediaUploadPolicy::class) ? 25*1024*1024 : 10*1024*1024);
        foreach (['upload_max_filesize','post_max_size'] as $setting) {
            $bound=AdminController::uploadLimitBytes((string)ini_get($setting));
            if ($bound>0) { $limit=min($limit,$bound); }
        }
        return $limit;
    }

    /** Zdjęcie dodane na innym ekranie trafia też do biblioteki. */
    public function addImage(array $file, array $user): array
    {
        $type = is_string($file['tmp_name'] ?? null) && is_uploaded_file($file['tmp_name']) ? (string)(new \finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']) : '';
        if ($type!=='' && !str_starts_with($type,'image/')) { throw new \InvalidArgumentException('Użyj zdjęcia JPG, PNG, GIF, AVIF lub WebP.'); }
        $item=$this->upload($file);
        $this->activity->log($user,'media.uploaded','media',$item['id'],null,['path'=>$item['path'],'filename'=>$item['filename']]);
        return $item;
    }

    private function result(bool $json, array $data, int $status=200): void
    {
        if ($json) {
            http_response_code($status);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode($data,JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
            return;
        }
        if ($status===200) { Url::redirect('/admin/media?saved=1'); }
    }

    public function screen(array $user): void
    {
        header('Cache-Control: private, no-store');
        $json = ($_GET['format'] ?? '')==='json';
        $notice = isset($_GET['saved']) ? '<p class="notice" role="status">Zmiany zapisane.</p>' : '';
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET')==='POST') {
            try {
                if (!is_string($_POST['_csrf'] ?? null) || !Csrf::verify($_POST['_csrf'])) {
                    throw new \InvalidArgumentException('Odśwież formularz i spróbuj ponownie.');
                }
                $items=[];
                if (isset($_POST['media_id'])) {
                    $this->update((int)$_POST['media_id']);
                } else {
                    $files=$_FILES['upload'] ?? [];
                    if (is_array($files['name'] ?? null)) {
                        foreach (array_keys($files['name']) as $i) {
                            $items[]=$this->upload(array_map(static fn($field)=>$field[$i] ?? null,$files));
                        }
                    } else { $items[]=$this->upload($files); }
                }
                foreach ($items as $item) {
                    $this->activity->log($user,'media.uploaded','media',$item['id'],null,['path'=>$item['path'],'filename'=>$item['filename']]);
                }
                $this->result($json,['items'=>$items]);
                return;
            } catch (\Throwable $e) {
                $message=$e instanceof \InvalidArgumentException ? $e->getMessage() : 'Zapis pliku nie powiódł się.';
                if ($json) { $this->result(true,['error'=>$message],422); return; }
                $notice='<p role="alert" class="error">'.self::h($message).'</p>';
            }
        }
        if (isset($_GET['file'])) {
            $this->details((int)$_GET['file'],$user,$notice);
            return;
        }
        $search=mb_substr(trim((string)($_GET['q'] ?? '')),0,120);
        $type=(string)($_GET['type'] ?? '');
        $from=" FROM cms_media m LEFT JOIN cms_settings s ON s.setting_key=CONCAT('media.',m.id) WHERE (m.filename LIKE ? OR m.path LIKE ? OR JSON_UNQUOTE(JSON_EXTRACT(s.setting_value,'$.alt')) LIKE ?) ";
        $from.=" AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(s.setting_value,'$.archived')),'0')=".($type==='archive' ? "'1'" : "'0'");
        if ($type==='images') { $from.=" AND m.mime_type LIKE 'image/%'"; }
        if ($type==='files') { $from.=" AND (m.mime_type NOT LIKE 'image/%' OR m.mime_type IS NULL)"; }
        $query=array_fill(0,3,'%'.$search.'%');
        $count=$this->pdo->prepare('SELECT COUNT(*)'.$from);
        $count->execute($query);
        $total=(int)$count->fetchColumn();
        $pages=max(1,(int)ceil($total/36));
        $page=min($pages,max(1,(int)($_GET['page'] ?? 1)));
        $stmt=$this->pdo->prepare("SELECT m.id,m.filename,m.path,m.mime_type,m.size,JSON_UNQUOTE(JSON_EXTRACT(s.setting_value,'$.alt')) AS alt".$from.' ORDER BY m.id DESC LIMIT 36 OFFSET '.(($page-1)*36));
        $stmt->execute($query);
        $items=$stmt->fetchAll(PDO::FETCH_ASSOC);
        $maxBytes=$this->limit;
        $limitLabel='Maksymalny rozmiar jednego pliku to '.str_replace('.',',',(string)round($maxBytes/1048576,2)).' MB.';
        if ($json) { $this->result(true,compact('items','page','pages','total','maxBytes','limitLabel')); return; }
        $archive=$type==='archive';
        $nav='<nav class="actions rkv-tabs" aria-label="Pliki w bibliotece">';
        foreach ([false=>'Biblioteka',true=>'Archiwum'] as $archived=>$name) {
            $active=(bool)$archived===$archive;
            $link='/admin/media'.($archived?'?type=archive':'');
            $nav.='<a class="button'.($active?'':' secondary').'" href="'.$link.'"'.($active?' aria-current="page"':'').'>'.$name.'</a>';
        }
        $html=$notice.$nav.'</nav>';
        $html.=$archive ? '<p class="rkv-hint">Otwórz plik i wybierz „Przywróć do biblioteki”. Archiwizacja nie usuwa zdjęć ze strony.</p>' : '<section class="panel"><form data-uploads data-max-bytes="'.$maxBytes.'" method="post" enctype="multipart/form-data">'.Csrf::field()
            .'<label class="rkv-drop">Przeciągnij tutaj zdjęcia lub wybierz je z komputera<input name="upload[]" type="file" accept=".jpg,.jpeg,.png,.gif,.webp,.avif,.pdf" multiple required></label>'
            .'<small>JPG, PNG, WebP, GIF, AVIF lub PDF. '.self::h($limitLabel).'</small> <button>Wgraj pliki</button><output aria-live="polite"></output></form></section>';
        $html.='<section class="panel"><form method="get" class="rkv-toolbar filters"><label>Szukaj<input type="search" name="q" value="'.self::h($search).'" placeholder="Nazwa lub opis"></label><label>Rodzaj<select name="type">';
        foreach ([''=>'Wszystkie','images'=>'Zdjęcia','files'=>'Dokumenty','archive'=>'Archiwum'] as $key=>$label) {
            $html.='<option value="'.$key.'"'.($key===$type ? ' selected':'').'>'.$label.'</option>';
        }
        $html.='</select></label><button class="secondary">Szukaj</button></form>'.($total ? '' : '<p class="rkv-hint">Nie ma tu jeszcze plików.</p>').'<div class="rkv-cards">';
        foreach ($items as $item) {
            $html.='<a class="rkv-file" href="/admin/media?file='.(int)$item['id'].'">'.self::preview($item,true).'<b>'.self::h($item['filename']).'</b><small>'.number_format($item['size']/1024,0,',',' ').' KB</small></a>';
        }
        $html.='</div><div class="actions">';
        foreach ([$page-1=>'Poprzednia', $page+1=>'Następna'] as $target=>$label) {
            if ($target>0 && $target<=$pages) { $html.='<a class="button secondary" href="?'.self::h(http_build_query(['q'=>$search,'type'=>$type,'page'=>$target])).'">'.$label.'</a>'; }
        }
        $this->view->render('Biblioteka zdjęć i plików',$html.($pages>1 ? '<span>Strona '.$page.' z '.$pages.'</span>' : '').'</div></section>',$user);
    }

    private static function preview(array $item, bool $small=false): string
    {
        return preg_match('~^/(?!/)[^?#]+[.](?:png|jpe?g|webp|gif|avif)$~iD',$item['path'])
            ? '<img loading="lazy" decoding="async" src="'.self::h($small ? Thumbnail::url($item['path']) : $item['path']).'" alt="'.self::h($item['alt'] ?? '').'">'
            : '<span>Dokument</span>';
    }

    private function file(int $id): ?array
    {
        $s=$this->pdo->prepare("SELECT m.*,s.setting_value FROM cms_media m LEFT JOIN cms_settings s ON s.setting_key=CONCAT('media.',m.id) WHERE m.id=?");
        $s->execute([$id]);
        $row=$s->fetch(PDO::FETCH_ASSOC);
        return $row ? $row + (json_decode((string)$row['setting_value'],true) ?: []) : null;
    }

    private function update(int $id): void
    {
        $row=$this->file($id);
        $name=trim((string)($_POST['filename'] ?? ''));
        if (!$row || $name==='' || mb_strlen($name)>255) { throw new \InvalidArgumentException('Sprawdź nazwę pliku.'); }
        $value=['alt'=>mb_substr(trim((string)($_POST['alt'] ?? '')),0,500),'archived'=>(int)($row['archived'] ?? 0)];
        if (isset($_POST['toggle_archive'])) { $value['archived']=1-$value['archived']; }
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare('UPDATE cms_media SET filename=? WHERE id=?')->execute([$name,$id]);
            $this->pdo->prepare('INSERT INTO cms_settings(setting_key,setting_value) VALUES(?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)')->execute(['media.'.$id,json_encode($value,JSON_THROW_ON_ERROR)]);
            $this->pdo->commit();
        } catch (\Throwable $e) { $this->pdo->rollBack(); throw $e; }
    }

    private function details(int $id, array $user, string $notice): void
    {
        $file=$this->file($id);
        if (!$file) { http_response_code(404); $this->view->render('Nie znaleziono pliku','<a href="/admin/media">Biblioteka</a>',$user); return; }
        $usage=[];
        $needle=$file['path'];
        $sources=['cms_pages'=>['title','content','blocks_json','featured_image','og_image'],'business_services'=>['title','featured_image'],'business_case_studies'=>['title','cover_image'],'catalog_products'=>['name','image','image_url','gallery_json','description'],'cms_settings'=>['setting_key','setting_value']];
        foreach ($sources as $table=>$fields) {
            $columns=$this->pdo->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?');
            $columns->execute([$table]);
            $present=$columns->fetchAll(PDO::FETCH_COLUMN);
            $title=array_shift($fields);
            $where=array_map(static fn($field)=>"INSTR($field,?) OR INSTR($field,?)",array_intersect($fields,$present));
            if (!$where || !in_array($title,$present,true)) { continue; }
            $s=$this->pdo->prepare("SELECT $title FROM $table WHERE ".implode(' OR ',$where).' LIMIT 50');
            $s->execute(array_merge(...array_fill(0,count($where),[$needle,str_replace('/','\/',$needle)])));
            foreach ($s->fetchAll(PDO::FETCH_COLUMN) as $result) {
                $usage[]=$table==='cms_settings' ? 'Ustawienia strony' : $result;
            }
        }
        if ($hook=$this->view->editor('media_usage')) { $usage=array_merge($usage,$hook($needle)); }
        $links=[];
        if ($hook=$this->view->editor('media_links')) {
            foreach ($hook($needle,$user) as $url=>$name) {
                if (str_starts_with($url,'/admin/')) { $links[]='<a href="'.self::h($url).'">'.self::h($name).'</a>'; }
            }
        }
        if (!$links && $usage) { $links[]=self::h(implode(', ',array_unique($usage))); }
        $html=$notice.'<section class="panel"><a href="/admin/media'.(!empty($file['archived'])?'?type=archive':'').'">← '.(!empty($file['archived'])?'Archiwum':'Biblioteka').'</a><div class="rkv-preview">'.self::preview($file).'</div>'
            .'<form method="post">'.Csrf::field().'<input type="hidden" name="media_id" value="'.$id.'">'
            .'<label class="field">Nazwa w bibliotece<input name="filename" maxlength="255" value="'.self::h($file['filename']).'" required></label>'
            .'<label class="field">Opis zdjęcia dla czytników ekranu<textarea name="alt" maxlength="500">'.self::h($file['alt'] ?? '').'</textarea></label>'
            .'<p>'.($links ? 'Plik jest używany w następujących miejscach<br>'.implode('<br>',$links) : 'Nie znaleziono odwołań w sprawdzonych treściach.').'</p>'
            .'<p>Usunięcie z biblioteki przenosi plik do archiwum. Zdjęcie pozostanie widoczne na opublikowanych stronach.</p>'
            .'<div class="actions"><button>Zapisz</button><button class="secondary" name="toggle_archive" value="1" data-archive>'.(!empty($file['archived']) ? 'Przywróć do biblioteki':'Przenieś do archiwum').'</button></div></form></section>';
        $this->view->render('Szczegóły pliku',$html,$user);
    }
}
