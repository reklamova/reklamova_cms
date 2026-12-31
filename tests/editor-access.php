<?php
declare(strict_types=1);

use Reklamova\Cms\Auth\PermissionManager;
use Reklamova\Cms\Pages\PageRenderer;

if (PHP_SAPI !== 'cli') { exit(1); }
require dirname(__DIR__).'/app/core/Content/TextFormatter.php';
require dirname(__DIR__).'/app/core/Pages/PageRenderer.php';
require dirname(__DIR__).'/app/core/Auth/PermissionManager.php';

$check = static function (bool $ok, string $test): void {
    if (!$ok) { throw new RuntimeException($test); }
};
$renderer = new PageRenderer();
$page = ['title'=>'Studio'];
foreach (['cta','form'] as $type) {
    $page[$type.'_config_json'] = json_encode(['enabled'=>true,'title'=>'End '.$type], JSON_THROW_ON_ERROR);
}
foreach ([[],['cta'],['form'],['form','cta']] as $placed) {
    $blocks = array_map(static fn(string $type)=>['type'=>$type,'title'=>'Section '.$type],$placed);
    $html = $renderer->render($page + ['blocks_json'=>json_encode($blocks,JSON_THROW_ON_ERROR)]);
    foreach (['cta','form'] as $type) {
        $check(substr_count($html,'class="cms-block cms-'.$type.' ') === 1,'duplicate '.$type);
        $check(str_contains($html,(in_array($type,$placed,true) ? 'Section ' : 'End ').$type),'wrong section '.$type);
    }
}

// Simulate technical permissions left in an old role or user grant.
$db = new class extends PDO {
    public function __construct() {}
    public function prepare(string $query, array $options=[]): PDOStatement|false
    {
        return new class extends PDOStatement {
            public function execute(?array $params=null): bool { return true; }
            public function fetchAll(int $mode=PDO::FETCH_DEFAULT,mixed ...$args): array {
                return ['manage_updates','manage_modules','view_logs','manage_privacy_scripts'];
            }
        };
    }
};
$acl = new PermissionManager($db,[]);
foreach (['cms.reklamova.pl','client.example.test'] as $host) {
    $_SERVER['HTTP_HOST']=$host;
    foreach (['client_admin','editor','admin','administrator','super_admin','developer'] as $role) {
        $agency = in_array($role,['super_admin','developer'],true);
        $user = ['id'=>1,'role'=>$role];
        $check($acl->isInternalUser($user)===$agency,'wrong mode '.$role);
        $check($acl->can($user,'manage_pages'),'lost editor '.$role);
        foreach (['manage_modules','manage_theme','manage_updates','view_system_health','view_logs','manage_privacy_scripts'] as $permission) {
            $check($acl->can($user,$permission)===$agency,$role.' '.$permission);
        }
    }
}
echo "PASS page section priority and client/agency separation\n";

require dirname(__DIR__).'/app/core/Admin/AdminController.php';
$parse = new ReflectionMethod(\Reklamova\Cms\Admin\AdminController::class,'uploadLimitBytes');
foreach (['0'=>0,'-1'=>0,'512'=>512,'128k'=>131072,'5M'=>5242880,'2G'=>2147483648] as $setting=>$bytes) {
    $check($parse->invoke(null,(string)$setting)===$bytes,'upload limit '.$setting);
}
echo "PASS upload limits\n";
