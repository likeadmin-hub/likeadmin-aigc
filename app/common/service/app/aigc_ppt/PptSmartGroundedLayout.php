<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

use DOMElement;
use DOMText;
use DOMXPath;

/** Rebalance a model-authored row after grounding removes its body copy. */
final class PptSmartGroundedLayout
{
    public static function compact(DOMElement $root, array $affectedParents): bool
    {
        if ($affectedParents === []) return false;
        $xpath = new DOMXPath($root->ownerDocument);
        $plans = [];
        foreach ($affectedParents as $parent) {
            for ($row = $parent; $row instanceof DOMElement && $row !== $root; $row = $row->parentNode) {
                $layout = self::horizontalLayout($row);
                if ($layout === null) continue;
                $id = spl_object_id($row);
                if (isset($plans[$id])) break;
                $items = self::items($row, $xpath);
                if ($items === null) continue;
                $plans[$id] = [$row, $layout, $items];
                break;
            }
        }
        foreach ($plans as [$row, $layout, $items]) self::apply($row, $layout, $items);
        return $plans !== [];
    }

    private static function horizontalLayout(DOMElement $element): ?string
    {
        $class = $element->getAttribute('class');
        $style = $element->getAttribute('style');
        $hasColumns = preg_match('~(?:^|[\s:])grid-cols-(?:[2-9]\d*|\[[^\]]+\])(?:\s|$)~', $class)
            || preg_match('~(?:^|;)\s*grid-template-columns\s*:\s*[^;]+~i', $style);
        if ($hasColumns && (preg_match('~(?:^|\s)(?:inline-)?grid(?:\s|$)~', $class)
            || preg_match('~(?:^|;)\s*display\s*:\s*(?:inline-)?grid\b~i', $style))) {
            return preg_match('~(?:^|;)\s*grid-template-areas\s*:~i', $style) ? null : 'grid';
        }
        if (preg_match('~(?:^|[\s:])flex-(?:col(?:-reverse)?|row-reverse)(?:\s|$)~', $class)
            || preg_match('~(?:^|;)\s*flex-(?:direction|flow)\s*:\s*(?:column|row-reverse)\b~i', $style)) return null;
        return preg_match('~(?:^|\s)(?:inline-)?flex(?:\s|$)~', $class)
            || preg_match('~(?:^|;)\s*display\s*:\s*(?:inline-)?flex\b~i', $style) ? 'flex' : null;
    }

    private static function items(DOMElement $row, DOMXPath $xpath): ?array
    {
        $items = [];
        $hasLabel = false;
        foreach ($row->childNodes as $child) {
            if ($child instanceof DOMText && trim($child->textContent) !== '') return null;
            if (!$child instanceof DOMElement) continue;
            $class = $child->getAttribute('class');
            $style = $child->getAttribute('style');
            if (preg_match('~(?:^|[\s:])(?:absolute|fixed)(?:\s|$)~', $class)
                || preg_match('~(?:^|;)\s*position\s*:\s*(?:absolute|fixed)\b~i', $style)) {
                if (trim($child->textContent) === '' && $child->getElementsByTagName('*')->length === 0) continue;
                return null;
            }
            if (!in_array(strtolower($child->tagName), ['article', 'div', 'figure', 'li', 'section'], true)
                || preg_match('~(?:^|[\s:])(?:col|row)-(?:span|start|end)-~', $class)
                || preg_match('~(?:^|;)\s*grid-(?:area|row|column)[\w-]*\s*:~i', $style)) return null;
            if (trim($child->textContent) === '') return null;
            if ($xpath->query('.//*[self::canvas or self::img or self::video or self::table]', $child)->length !== 0) return null;
            $connectors = [];
            foreach ($child->getElementsByTagName('svg') as $svg) {
                if ($svg->parentNode === $child && self::decorativeConnector($svg)) {
                    $connectors[] = $svg;
                } elseif (!self::smallIcon($svg)) {
                    return null;
                }
            }
            $body = self::bodyLength($child, $xpath);
            $hasLabel = $hasLabel || $body === 0;
            $items[] = [$child, $body, $connectors];
        }
        return $hasLabel && count($items) > 1 ? $items : null;
    }

    private static function bodyLength(DOMElement $item, DOMXPath $xpath): int
    {
        $excluded = 'ancestor::script or ancestor::style or ancestor::svg or ancestor::*[@aria-hidden="true" or @data-decorative="true"]';
        $paragraph = '';
        foreach ($xpath->query('.//text()[(ancestor::p or ancestor::blockquote or ancestor::dd) and not('.$excluded.')]', $item) as $text) {
            $paragraph .= trim($text->textContent);
        }
        if ($paragraph !== '') return mb_strlen($paragraph);

        // Some generated cards use styled divs rather than a semantic paragraph.
        $plain = '';
        $headings = 'ancestor::h1 or ancestor::h2 or ancestor::h3 or ancestor::h4 or ancestor::h5 or ancestor::h6';
        foreach ($xpath->query('.//text()[not('.$excluded.' or '.$headings.')]', $item) as $text) {
            $plain .= ' '.trim($text->textContent);
        }
        $length = mb_strlen(trim($plain));
        return $length >= 40 ? $length : 0;
    }

    private static function smallIcon(DOMElement $svg): bool
    {
        foreach (['width', 'height'] as $name) {
            $value = $svg->getAttribute($name);
            if (!preg_match('~^([\d.]+)(?:px)?$~', $value, $size) || (float)$size[1] > 64) return false;
        }
        return true;
    }

    private static function decorativeConnector(DOMElement $svg): bool
    {
        if (trim($svg->textContent) !== '' || !preg_match('~(?:^|\s)pointer-events-none(?:\s|$)~', $svg->getAttribute('class'))) return false;
        $lines = $svg->getElementsByTagName('*');
        if ($lines->length === 0) return false;
        foreach ($lines as $line) {
            if (!in_array($line->tagName, ['line', 'polyline'], true) || !$line->hasAttribute('stroke-dasharray')) return false;
        }
        return true;
    }

    private static function apply(DOMElement $row, string $layout, array $items): void
    {
        $largest = max(array_column($items, 1));
        $tracks = [];
        foreach ($items as [$card, $body, $connectors]) {
            $weight = $largest === 0 ? '1' : sprintf('%.2F', 0.7 + $body / $largest);
            $tracks[] = "minmax(0,{$weight}fr)";
            if ($layout === 'flex') self::style($card, "flex:{$weight} 1 0%;min-width:0");
            if ($body === 0) self::style($card, 'height:auto;min-height:0');
            if ($connectors !== []) self::style($card, 'position:relative');
            foreach ($connectors as $connector) {
                $connector->setAttribute('aria-hidden', 'true');
                $connector->setAttribute('data-decorative', 'true');
                self::style($connector, 'position:absolute;inset:0;width:100%;height:100%');
            }
        }
        self::style($row, 'align-items:center;height:auto;min-height:0;flex:none');
        if ($layout === 'grid' && $largest > 0) self::style($row, 'grid-template-columns:'.implode(' ', $tracks));
    }

    private static function style(DOMElement $element, string $rules): void
    {
        $previous = rtrim($element->getAttribute('style'), " ;\n\r\t");
        $element->setAttribute('style', $previous === '' ? $rules : $previous.';'.$rules);
    }
}
