<?php

namespace App\Support;

use DOMDocument;
use DOMElement;
use DOMNode;

class HtmlSanitizer
{
    private const ALLOWED_TAGS = [
        'p', 'br', 'strong', 'b', 'em', 'i', 'u', 's',
        'ul', 'ol', 'li', 'h3', 'h4', 'blockquote', 'code', 'a',
    ];

    private const DROP_WITH_CONTENT = [
        'script', 'style', 'iframe', 'object', 'embed',
        'form', 'input', 'textarea', 'select', 'svg', 'math',
    ];

    /**
     * Sanitize rich text HTML with a strict allowlist of semantic formatting tags.
     */
    public static function sanitize(?string $html): ?string
    {
        if ($html === null) {
            return null;
        }

        $trimmed = trim($html);
        if ($trimmed === '') {
            return '';
        }

        if (!str_contains($trimmed, '<')) {
            return $trimmed;
        }

        $prevUseErrors = libxml_use_internal_errors(true);
        $doc = new DOMDocument('1.0', 'UTF-8');
        $wrapped = '<?xml encoding="utf-8" ?><div id="pkl-root">' . $trimmed . '</div>';
        $doc->loadHTML($wrapped, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();
        libxml_use_internal_errors($prevUseErrors);

        $root = $doc->getElementById('pkl-root');
        if (!$root) {
            return strip_tags($trimmed);
        }

        self::cleanNodeChildren($root);

        $output = '';
        foreach ($root->childNodes as $child) {
            $output .= $doc->saveHTML($child);
        }

        $output = trim($output);
        if ($output === '' || strip_tags($output) === '') {
            return '';
        }

        return $output;
    }

    private static function cleanNodeChildren(DOMNode $parent): void
    {
        $children = [];
        foreach ($parent->childNodes as $child) {
            $children[] = $child;
        }

        foreach ($children as $child) {
            if ($child->nodeType === XML_COMMENT_NODE) {
                $parent->removeChild($child);
                continue;
            }

            if ($child->nodeType !== XML_ELEMENT_NODE) {
                continue;
            }

            /** @var DOMElement $child */
            $tag = strtolower($child->tagName);

            if (in_array($tag, self::DROP_WITH_CONTENT, true)) {
                $parent->removeChild($child);
                continue;
            }

            self::cleanNodeChildren($child);

            if (!in_array($tag, self::ALLOWED_TAGS, true)) {
                while ($child->firstChild) {
                    $parent->insertBefore($child->firstChild, $child);
                }
                $parent->removeChild($child);
                continue;
            }

            $attrs = [];
            foreach ($child->attributes as $attr) {
                $attrs[] = $attr->nodeName;
            }
            foreach ($attrs as $attrName) {
                if ($tag === 'a' && strtolower($attrName) === 'href') {
                    continue;
                }
                $child->removeAttribute($attrName);
            }

            if ($tag === 'a') {
                $href = trim((string) $child->getAttribute('href'));
                if (!SafeLink::isValidCustomUrl($href)) {
                    while ($child->firstChild) {
                        $parent->insertBefore($child->firstChild, $child);
                    }
                    $parent->removeChild($child);
                    continue;
                }
                $child->setAttribute('href', $href);
                $child->setAttribute('rel', 'noopener noreferrer');
                if (str_starts_with($href, 'https://')) {
                    $child->setAttribute('target', '_blank');
                }
            }
        }
    }
}
