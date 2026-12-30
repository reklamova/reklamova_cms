<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { exit(1); }
require dirname(__DIR__).'/app/core/Admin/EditorialMap.php';

$snippet = new ReflectionMethod(\Reklamova\Cms\Admin\EditorialMap::class, 'snippet');
$blocks = json_encode([['type'=>'text','title'=>'Historia','rich'=>'<p>Zaczęliśmy w&nbsp;garażu <b>dziadka</b>.</p>','button_url'=>'/oferta']], JSON_UNESCAPED_UNICODE);
foreach ([
    ['Dębowy stół', 'dębowy', 'Dębowy stół'],
    ['<p class="stol">Krzesło</p>', 'class', ''],
    [$blocks, 'garażu dziadka', 'Zaczęliśmy w garażu dziadka'],
    [$blocks, '/oferta', ''],
    [$blocks, 'title', ''],
    ['', 'x', ''],
] as [$value, $query, $expected]) {
    $actual = $snippet->invoke(null, $value, $query);
    if ($expected === '' ? $actual !== '' : !str_contains($actual, $expected)) {
        throw new RuntimeException("Search '$query' returned '$actual'");
    }
}
echo "PASS editor search snippets\n";
