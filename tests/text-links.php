<?php
declare(strict_types=1);

use Reklamova\Cms\Content\TextFormatter;
use Reklamova\Cms\Modules\Catalog\CatalogGallery;

if (PHP_SAPI !== 'cli') { exit(1); }
require dirname(__DIR__) . '/app/core/Content/TextFormatter.php';
require dirname(__DIR__) . '/app/modules/catalog/src/CatalogGallery.php';

foreach ([
    "Zażółć <b>\nx" => "Zażółć &lt;b&gt;<br />\nx",
    '[Katalog](/oferta)' => '<a href="/oferta">Katalog</a>',
    '[A"](https://example.test/a?b=1&c=2){new-tab}' => '<a href="https://example.test/a?b=1&amp;c=2" target="_blank" rel="noopener noreferrer">A&quot;</a>',
    '[x](javascript:alert(1))' => '[x](javascript:alert(1))',
    '[x](//obcy.test)' => '[x](//obcy.test)',
] as $text => $html) {
    if (TextFormatter::withLinks($text) !== $html) { throw new RuntimeException('Link: ' . $text . ' => ' . TextFormatter::withLinks($text)); }
}
if (CatalogGallery::json("/a.jpg\r\n/b.jpg\n/a.jpg\n") !== '["/a.jpg","/b.jpg"]' || CatalogGallery::json('') !== null) { throw new RuntimeException('Gallery list'); }
try { CatalogGallery::items('javascript:x'); throw new LogicException('Gallery scheme'); } catch (InvalidArgumentException) {}
echo "PASS text links and gallery\n";
