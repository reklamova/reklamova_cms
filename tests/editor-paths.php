<?php
declare(strict_types=1);

use Reklamova\Cms\Admin\EditorialMap;

if (PHP_SAPI !== 'cli') { exit(1); }
require dirname(__DIR__).'/app/core/Admin/EditorialMap.php';
foreach ([
    '/' => '/',
    '/abc/' => '/abc',
    '/zażółć/Model 1,05 + A–B&X=Y!' => '/zażółć/Model 1,05 + A–B&X=Y!',
    '/abc/../x' => null, '/abc/./z' => null, '//other.test' => null,
    '/abc//d/' => '/abc//d', '///example.test' => null, '/a?x' => null, '/a#x' => null,
    '/a\\file' => null, '/a%2fb' => null, '/x"><' => null,
    "/a\tx" => null, "/x\n" => null, '' => null,
] as $path => $expected) {
    if (EditorialMap::pathKey($path) !== $expected) {
        throw new RuntimeException('Unexpected editor path result');
    }
}
echo "PASS imported paths, trailing slashes and invalid path rejection\n";
