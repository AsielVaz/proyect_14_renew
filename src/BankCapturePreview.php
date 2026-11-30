<?php

declare(strict_types=1);

namespace App;

use DOMDocument;
use DOMXPath;

final class BankCapturePreview
{
    public static function html(string $capture): ?string
    {
        if (!preg_match('/<(?:html|body|table|div|p|pre|span)\b/i', $capture)) {
            return null;
        }

        $document = new DOMDocument('1.0', 'UTF-8');
        if (!$document->loadHTML('<?xml encoding="UTF-8">' . $capture, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return null;
        }

        $xpath = new DOMXPath($document);
        $allowedElements = array_fill_keys(explode(' ', 'html head title body style table caption colgroup col thead tbody tfoot tr th td '
            . 'div p span br hr a b strong i em u s small sub sup font pre code ul ol li h1 h2 h3 h4 h5 h6 center comment'), true);
        $allowedAttributes = array_fill_keys(explode(' ', 'class id style align valign width height bgcolor background-color border '
            . 'bordercolor cellpadding cellspacing frame rules colspan rowspan span scope color face size nowrap title'), true);
        foreach ($xpath->query('//*') as $element) {
            if (!isset($allowedElements[$element->tagName])) {
                $element->parentNode?->removeChild($element);
                continue;
            }
            for ($index = $element->attributes->length - 1; $index >= 0; $index--) {
                $attribute = $element->attributes->item($index);
                if (!isset($allowedAttributes[$attribute->name])) {
                    $element->removeAttributeNode($attribute);
                }
            }
        }

        $body = $document->getElementsByTagName('body')->item(0);
        if ($body === null) {
            return null;
        }
        $head = $document->getElementsByTagName('head')->item(0);
        $styles = '';
        if ($head !== null) {
            foreach ($head->getElementsByTagName('style') as $stylesheet) {
                $styles .= $document->saveHTML($stylesheet);
            }
        }

        return '<!doctype html><html lang="es"><head><meta charset="utf-8">'
            . '<meta http-equiv="Content-Security-Policy" content="default-src \'none\'; style-src \'unsafe-inline\'; base-uri \'none\'; form-action \'none\'">'
            . '<style>body{margin:16px;color:#171719;background:#fff;font-family:Arial,sans-serif}table{max-width:none}</style>'
            . $styles . '</head>' . $document->saveHTML($body) . '</html>';
    }
}
