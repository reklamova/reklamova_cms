<?php
declare(strict_types=1);

use Reklamova\Cms\Pages\RichText;
use Reklamova\Cms\Pages\PageRenderer;
if (PHP_SAPI !== 'cli') { exit(1); }
require dirname(__DIR__).'/app/core/Pages/RichText.php';
require dirname(__DIR__).'/app/core/Content/TextFormatter.php';
require dirname(__DIR__).'/app/core/Pages/PageRenderer.php';

$examples=[
    '<p>Żółć &amp; Łódź <strong>ważne</strong></p>'=>'<p>Żółć &amp; Łódź <strong>ważne</strong></p>',
    '<div style="color:red"><em data-id="7">tekst</em></div>'=>'<div><em>tekst</em></div>',
    '<p><a href="/oferta" title="Test">Oferta</a></p>'=>'<p><a href="/oferta">Oferta</a></p>',
    '<p><img src="/uploads/2026/12/test.webp" alt="Montaż"></p>'=>'<p><img src="/uploads/2026/12/test.webp" alt="Montaż" loading="lazy"></p>',
    '<p><img src="https://example.test/test.webp" alt="Obcy plik"></p>'=>'<p></p>',
];
foreach ($examples as $source=>$expected) {
    $out=RichText::clean($source);
    if ($out!==$expected || RichText::clean($out)!==$out) { throw new RuntimeException('Unexpected rich text output'); }
}
$page=['title'=>'Przykład','blocks_json'=>json_encode([['type'=>'text','text'=>'Opis & zdjęcie'],['type'=>'text','rich'=>'<strong>Ważne</strong>']],JSON_THROW_ON_ERROR)];
$out=(new PageRenderer())->render($page);
if (!str_contains($out,'Opis &amp; zdjęcie') || !str_contains($out,'<strong>Ważne</strong>')) { throw new RuntimeException('Lost page content'); }
echo "PASS editor formatting and original text blocks\n";
