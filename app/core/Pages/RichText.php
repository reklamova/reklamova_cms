<?php
declare(strict_types=1);
namespace Reklamova\Cms\Pages;

/** Rebuild the editor subset. Never output pasted attributes, styles or arbitrary HTML. */
final class RichText
{
    /** Existing plain text stays plain. Styled fields use only the page editor subset. */
    public static function formatted(string $value): string
    {
        if (!preg_match('~</?[a-z][^>]*>~i',$value)) { return trim($value); }
        return trim(self::clean($value));
    }

    public static function paragraphs(string $value,string $class=''): string
    {
        $attr=$class!==''?' class="'.htmlspecialchars($class,ENT_QUOTES).'"':'';
        if (!preg_match('~</?[a-z][^>]*>~i',$value)) {
            return '<p'.$attr.'>'.str_replace("\n",'<br>',htmlspecialchars(str_replace("\r",'',$value),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8')).'</p>';
        }
        $body=self::clean($value);
        return preg_match('~<(?:p|div|ul|ol|h[2-4]|blockquote)\b~i',$body)
            ? '<div'.$attr.'>'.$body.'</div>' : '<p'.$attr.'>'.$body.'</p>';
    }

    public static function clean(string $html): string
    {
        if (trim($html)==='') { return ''; }
        if (!class_exists(\DOMDocument::class)) { throw new \RuntimeException('Edytor wymaga rozszerzenia DOM.'); }
        $dom=new \DOMDocument('1.0','UTF-8');
        $dom->loadHTML('<!doctype html><html><head><meta charset="utf-8"></head><body>'.$html.'</body></html>',LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING);
        return self::children($dom->getElementsByTagName('body')->item(0));
    }

    private static function children(?\DOMNode $root): string
    {
        $out='';
        foreach ($root?->childNodes ?? [] as $node) {
            if ($node instanceof \DOMText) { $out.=htmlspecialchars($node->nodeValue,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); continue; }
            if (!$node instanceof \DOMElement) { continue; }
            $tag=strtolower($node->tagName);
            if (in_array($tag,['style','script','iframe','object','math','svg','template'],true)) { continue; }
            if ($tag==='br') { $out.='<br>'; continue; }
            if ($tag==='img') {
                $src=$node->getAttribute('src');
                if (preg_match('~^/(uploads|assets)/[a-zA-Z0-9_./-]+\.(?:jpe?g|png|gif|webp|avif)$~iD',$src) && !str_contains($src,'..')) {
                    $out.='<img src="'.$src.'" alt="'.htmlspecialchars($node->getAttribute('alt'),ENT_QUOTES).'" loading="lazy">';
                }
                continue;
            }
            $inner=self::children($node);
            if ($tag==='a' && preg_match('~^(?:https?://|mailto:|tel:|/(?!/)|#)[^\s\\\\]*$~iD',$node->getAttribute('href'))) {
                $out.='<a href="'.htmlspecialchars($node->getAttribute('href'),ENT_QUOTES).'">'.$inner.'</a>';
            } elseif (in_array($tag,['p','div','b','i','strong','em','ul','ol','li','h2','h3','h4','blockquote'],true)) {
                $out.='<'.$tag.'>'.$inner.'</'.$tag.'>';
            } else { $out.=$inner; }
        }
        return $out;
    }
}
