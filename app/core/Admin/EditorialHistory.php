<?php
declare(strict_types=1);
namespace Reklamova\Cms\Admin;

use PDO;

/** Previous versions of editable content only, never raw request data. */
final class EditorialHistory
{
    public function __construct(private PDO $pdo, private string $key) {}

    private function entries(): array
    {
        $query=$this->pdo->prepare('SELECT setting_value FROM cms_settings WHERE setting_key=?');
        $query->execute(['editor.history.'.$this->key]);
        return json_decode((string)$query->fetchColumn(),true) ?: [];
    }

    public function remember(array $values): void
    {
        $entries=$this->entries();
        $id=bin2hex(random_bytes(8));
        $entries=[$id=>['time'=>date('d.m.Y H:i:s'),'values'=>$values]]+$entries;
        $query=$this->pdo->prepare('INSERT INTO cms_settings (setting_key,setting_value) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)');
        $query->execute(['editor.history.'.$this->key,json_encode(array_slice($entries,0,10,true),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)]);
    }

    public function selected(): ?array
    {
        $id=$_GET['revision'] ?? '';
        return is_string($id) && $id!=='' ? ($this->entries()[$id]['values'] ?? null) : null;
    }

    public function links(string $edit): string
    {
        $entries=$this->entries();
        if (!$entries) { return ''; }
        $html='<details class="panel"><summary>Historia zmian</summary><p>Otwórz poprzednią wersję. Aby ją przywrócić, kliknij Zapisz.</p>';
        foreach ($entries as $id=>$row) {
            $url=$edit.(str_contains($edit,'?')?'&':'?').'revision='.$id;
            $html.='<p><a href="'.htmlspecialchars($url,ENT_QUOTES).'">Wczytaj wersję z '.htmlspecialchars($row['time']).'</a></p>';
        }
        return $html.'</details>';
    }
}
