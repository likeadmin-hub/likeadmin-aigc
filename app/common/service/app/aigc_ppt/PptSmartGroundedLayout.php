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
        $xpath = new DOMXPath($root->ownerDocument);
        $pruned = self::pruneEmptyListRows($root, $affectedParents);
        $pruned = self::pruneEmptyLists($xpath, $root) || $pruned;
        $pruned = self::pruneTextOnlySvg($xpath, $root) || $pruned;
        foreach ($xpath->query('.//div[not(normalize-space(.)) and not(*[not(self::br)])]', $root) as $panel) {
            if ($panel->parentNode instanceof DOMElement && trim($panel->parentNode->textContent) !== ''
                && preg_match('~(?:^|\s)font-mono(?:\s|$)~', $panel->getAttribute('class')) && !self::hasReference($panel)) {
                $panel->parentNode->removeChild($panel);
                $pruned = true;
            }
        }
        foreach ($xpath->query('.//article[not(normalize-space(.)) and not(.//svg)]', $root) as $card) {
            if ($card->parentNode instanceof DOMElement && str_contains($card->parentNode->getAttribute('style'), 'align-items:center;height:auto;min-height:0;flex:none')) {
                $affectedParents[] = $card;
            }
        }
        if ($affectedParents === []) return $pruned;
        $pruned = self::pruneOverflowingSeparators($root, $affectedParents) || $pruned;
        $pruned = self::pruneOrphans($root, $affectedParents) || $pruned;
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
        return $pruned || $plans !== [];
    }

    private static function pruneEmptyListRows(DOMElement $root, array &$affectedParents): bool
    {
        $changed = false;
        foreach ($affectedParents as $parent) {
            for ($item = $parent; $item instanceof DOMElement && $item !== $root; $item = $item->parentNode) {
                if ($item->tagName !== 'li') continue;
                $list = $item->parentNode;
                if ($list instanceof DOMElement && in_array($list->tagName, ['ol', 'ul'], true) && self::orphan($item)) {
                    $list->removeChild($item);
                    $affectedParents[] = $list;
                    $changed = true;
                }
                break;
            }
        }
        return $changed;
    }

    private static function pruneEmptyLists(DOMXPath $xpath, DOMElement $root): bool
    {
        $changed = false;
        foreach (iterator_to_array($xpath->query('.//*[self::ul or self::ol][not(*) and not(normalize-space(.))]', $root)) as $list) {
            if (self::hasReference($list)) continue;
            $section = $list->parentNode;
            if (!$section instanceof DOMElement) continue;
            $heading = $section->firstElementChild;
            $column = $section->parentNode;
            // Drop a question without an answer when it is its own subsection and surrounding copy remains.
            if ($section->tagName === 'div' && $section->childElementCount === 2 && !self::hasReference($section)
                && $heading !== $list && preg_match('~^h[3-6]$~', $heading->tagName)
                && !self::hasReference($heading) && preg_match('~[?？]$~u', trim($heading->textContent))
                && trim($section->textContent) === trim($heading->textContent)
                && $column instanceof DOMElement && $column !== $root
                && trim($column->textContent) !== trim($section->textContent)) {
                $column->removeChild($section);
            } else {
                $section->removeChild($list);
            }
            $changed = true;
        }
        return $changed;
    }

    private static function pruneTextOnlySvg(DOMXPath $xpath, DOMElement $root): bool
    {
        $changed = false;
        foreach (iterator_to_array($xpath->query('.//svg[not(*) and normalize-space(.)]', $root)) as $svg) {
            $container = $svg->parentNode;
            if (!$container instanceof DOMElement || $container === $root || self::hasReference($svg)) continue;
            $copy = '';
            foreach ($xpath->query('.//text()[normalize-space(.) and not(ancestor::svg or ancestor::script or ancestor::style or ancestor::*[@aria-hidden="true" or @data-decorative="true"])]', $container) as $text) {
                $copy .= ' '.$text->textContent;
            }
            if ($copy === '') continue;
            $container->removeChild($svg);
            $changed = true;
            if (PptStandardCopy::numbers($copy) && $xpath->query('.//*[self::svg or self::img or self::canvas or self::video or self::table]', $container)->length === 0
                && (preg_match('~(?:^|[\s:])!?min-h-~', $container->getAttribute('class'))
                    || preg_match('~(?:^|;)\s*min-height\s*:~i', $container->getAttribute('style')))) {
                self::style($container, 'min-height:0');
            }
        }
        return $changed;
    }

    private static function pruneOverflowingSeparators(DOMElement $root, array $affectedParents): bool
    {
        $visited = [];
        $changed = false;
        foreach ($affectedParents as $parent) {
            for ($row = $parent; $row instanceof DOMElement && $row !== $root; $row = $row->parentNode) {
                if (self::horizontalLayout($row) !== 'grid') continue;
                $id = spl_object_id($row);
                if (isset($visited[$id])) continue;
                $visited[$id] = $row;
                $columns = self::gridColumns($row);
                if ($columns === null || $columns < 2) continue;
                foreach (self::overflowingSeparators($row, $columns) as $separator) {
                    $row->removeChild($separator);
                    $changed = true;
                }
            }
        }
        return $changed;
    }

    /**
     * A thin line interleaved between cards takes a grid cell and wraps the later cards.
     * Remove only the intervening lines when the authored columns fit the cards exactly.
     */
    private static function overflowingSeparators(DOMElement $row, int $columns): array
    {
        $cards = 0;
        $afterCard = false;
        $separators = [];
        foreach ($row->childNodes as $child) {
            if ($child instanceof DOMText && trim($child->textContent) !== '') return [];
            if (!$child instanceof DOMElement) continue;
            if (self::isThinSeparator($child)) {
                if (!$afterCard) return [];
                $separators[] = $child;
                $afterCard = false;
                continue;
            }
            if (self::gridRole($child, $columns) !== 'ordinary'
                || (trim($child->textContent) === '' && !self::orphan($child))) return [];
            $cards++;
            $afterCard = true;
        }
        return $afterCard && $cards === $columns ? $separators : [];
    }

    private static function isThinSeparator(DOMElement $element): bool
    {
        if (!in_array($element->tagName, ['div', 'span'], true) || $element->hasAttribute('style')) return false;
        $line = $element->firstElementChild ?? $element;
        if ($element->childElementCount > 1 || $line->hasAttribute('style') || !self::orphan($element)) return false;
        if ($line->tagName === 'svg') {
            $classes = preg_split('/\s+/', trim($element->getAttribute('class')));
            return $line->getAttribute('aria-hidden') === 'true' && in_array('pointer-events-none', $classes, true);
        }
        if ($line->childElementCount !== 0) return false;
        $classes = preg_split('/\s+/', trim($line->getAttribute('class')));
        return in_array('h-px', $classes, true) && in_array('w-full', $classes, true);
    }

    private static function pruneOrphans(DOMElement $root, array &$affectedParents): bool
    {
        $grids = [];
        foreach ($affectedParents as $parent) {
            for ($card = $parent; $card instanceof DOMElement && $card !== $root; $card = $row) {
                $row = $card->parentNode;
                if (!$row instanceof DOMElement || $row === $root) break;
                if (self::horizontalLayout($row) !== 'grid') continue;
                $columns = self::gridColumns($row);
                if ($columns !== null && $columns > 1 && self::gridRole($card, $columns) === 'ordinary'
                    && self::orphan($card)) {
                    $id = spl_object_id($row);
                    $grids[$id] ??= [$row, $columns, []];
                    $grids[$id][2][spl_object_id($card)] = $card;
                }
                break;
            }
        }
        $changed = false;
        foreach ($grids as [$row, $columns, $orphans]) {
            $ordinary = [];
            $hasCopy = false;
            foreach ($row->childNodes as $peer) {
                if ($peer instanceof DOMText && trim($peer->textContent) !== '') continue 2;
                if (!$peer instanceof DOMElement || isset($orphans[spl_object_id($peer)])) continue;
                $role = self::gridRole($peer, $columns);
                if ($role === null) continue 2;
                if ($role === 'ordinary') $ordinary[] = $peer;
                $hasCopy = $hasCopy || trim($peer->textContent) !== '';
            }
            if (!$hasCopy) continue;
            foreach ($affectedParents as $key => $parent) {
                for ($node = $parent; $node instanceof DOMElement && $node !== $row; $node = $node->parentNode) {
                    if (!isset($orphans[spl_object_id($node)])) continue;
                    unset($affectedParents[$key]);
                    break;
                }
            }
            $affectedParents[] = $row;
            foreach ($orphans as $orphan) $row->removeChild($orphan);
            if (count($ordinary) === 1 && trim($ordinary[0]->textContent) !== '') {
                self::style($ordinary[0], 'grid-column:1 / -1');
            } elseif (count($ordinary) > 1 && count($ordinary) < $columns && count($ordinary) === $row->childElementCount) {
                self::style($row, 'grid-template-columns:repeat('.count($ordinary).',minmax(0,1fr))');
            }
            $changed = true;
        }
        return $changed;
    }

    private static function gridRole(DOMElement $element, int $columns): ?string
    {
        if (!in_array($element->tagName, ['article', 'div', 'figure', 'li', 'section'], true)
            || preg_match('~(?:^|;)\s*(?:grid-(?:area|row|column)[\w-]*|order|position)\s*:~i', $element->getAttribute('style'))) return null;
        $role = 'ordinary';
        foreach (preg_split('/\s+/', trim($element->getAttribute('class'))) as $token) {
            if (!preg_match('~(?:^|:)!?(?:(?:col|row)-(?:span|start|end)-.*|order-.*|absolute|fixed|contents|hidden)$~D', $token)) continue;
            if ($token !== 'col-span-full' && $token !== 'col-span-'.$columns) return null;
            $role = 'full';
        }
        return $role;
    }

    private static function orphan(DOMElement $card): bool
    {
        if (trim($card->textContent) !== '' || $card->getElementsByTagName('svg')->length > 1) return false;
        $safeTags = ['article', 'div', 'li', 'section', 'span', 'p', 'br', 'svg', 'g', 'path', 'circle', 'rect', 'ellipse', 'line', 'polyline', 'polygon'];
        foreach ([$card, ...iterator_to_array($card->getElementsByTagName('*'))] as $element) {
            if (!in_array($element->tagName, $safeTags, true)
                || preg_match('~url\s*\(~i', $element->getAttribute('style').' '.$element->getAttribute('class'))) return false;
            if (self::hasReference($element)) return false;
            if ($element->tagName === 'svg' && !self::smallIcon($element)) return false;
        }
        return true;
    }

    private static function hasReference(DOMElement $element): bool
    {
        foreach ($element->attributes as $attribute) {
            if (trim($attribute->value) !== ''
                && preg_match('~^(?:id$|role$|title$|src$|href$|aria-(?!hidden$)|data-(?!decorative$))~i', $attribute->name)) return true;
        }
        return false;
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
        if (preg_match('~(?:^|;)\s*(?:(?:min-|max-)?(?:width|height)|transform|scale)\s*:~i', $svg->getAttribute('style'))) return false;
        $known = ['w' => false, 'h' => false];
        foreach (['w' => 'width', 'h' => 'height'] as $axis => $name) {
            if (!$svg->hasAttribute($name)) continue;
            $value = $svg->getAttribute($name);
            if (!preg_match('~^([0-9]+(?:\.[0-9]+)?)(?:px)?$~D', $value, $size) || (float)$size[1] > 64) return false;
            $known[$axis] = true;
        }
        foreach (preg_split('/\s+/', trim($svg->getAttribute('class'))) as $token) {
            if (preg_match('~(?:^|:)!?(?:scale-|min-[wh]-|max-[wh]-)~', $token)) return false;
            if (!preg_match('~(?:^|:)!?(w|h|size)-(.+)$~D', $token, $match)) continue;
            if (preg_match('~^\[([0-9]+(?:\.[0-9]+)?)px\]$~D', $match[2], $pixels)) {
                $size = (float)$pixels[1];
            } elseif (preg_match('~^[0-9]+(?:\.[0-9]+)?$~D', $match[2])) {
                $size = 4 * (float)$match[2];
            } else {
                return false;
            }
            if ($size > 64) return false;
            if ($match[1] !== 'h') $known['w'] = true;
            if ($match[1] !== 'w') $known['h'] = true;
        }
        return $known['w'] && $known['h'];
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
        foreach ($items as [$card, $body, $connectors]) {
            if ($layout === 'flex') {
                $weight = self::weight($body, $largest);
                self::style($card, "flex:{$weight} 1 0%;min-width:0");
            }
            if ($body === 0) self::style($card, 'height:auto;min-height:0');
            if ($connectors !== []) self::style($card, 'position:relative');
            foreach ($connectors as $connector) {
                $connector->setAttribute('aria-hidden', 'true');
                $connector->setAttribute('data-decorative', 'true');
                self::style($connector, 'position:absolute;inset:0;width:100%;height:100%');
            }
        }
        self::style($row, 'align-items:center;height:auto;min-height:0;flex:none');
        if ($layout === 'grid' && $largest > 0) self::rebalanceGrid($row, $items, $largest);
    }

    private static function rebalanceGrid(DOMElement $row, array $items, int $largest): void
    {
        $columns = self::gridColumns($row);
        if ($columns === null || $columns < 2 || $columns > count($items)) return;

        $lengths = array_fill(0, $columns, 0);
        foreach ($items as $index => [$card, $body]) {
            if (preg_match('~(?:^|[\s:])!?order-~', $card->getAttribute('class'))
                || preg_match('~(?:^|;)\s*order\s*:~i', $card->getAttribute('style'))) return;
            $column = $index % $columns;
            $lengths[$column] = max($lengths[$column], $body);
        }
        $tracks = array_map(
            static fn(int $body): string => 'minmax(0,'.self::weight($body, $largest).'fr)',
            $lengths
        );
        self::style($row, 'grid-template-columns:'.implode(' ', $tracks));
    }

    /** Read literal Tailwind columns active at the 1280px Smart canvas. */
    private static function gridColumns(DOMElement $row): ?int
    {
        $style = $row->getAttribute('style');
        if (preg_match('~(?:^|;)\s*(?:grid-auto-flow|grid)\s*:~i', $style)
            || preg_match('~(?:^|[\s:])!?grid-flow-~', $row->getAttribute('class'))) return null;
        if (preg_match_all('~(?:^|;)\s*grid-template-columns\s*:\s*([^;]+)~i', $style, $rules)) {
            if (!str_contains($style, 'align-items:center;height:auto;min-height:0;flex:none')) return null;
            $last = trim(end($rules[1]));
            if (preg_match('~^repeat\(([1-9]\d*),minmax\(0,1fr\)\)$~D', $last, $repeat)) return (int)$repeat[1];
            return preg_match('~^minmax\(0,\d+\.\d{2}fr\)(?: minmax\(0,\d+\.\d{2}fr\))*$~D', $last)
                ? substr_count($last, 'minmax(') : null;
        }
        $breakpoints = ['' => 0, 'sm' => 640, 'md' => 768, 'lg' => 1024, 'xl' => 1280, '2xl' => 1536];
        $active = [];
        foreach (preg_split('/\s+/', trim($row->getAttribute('class'))) as $token) {
            if (!preg_match('~^(?:(.*):)?(!?)grid-cols-(.+)$~D', $token, $match)) continue;
            $width = $breakpoints[$match[1]] ?? null;
            if ($width !== null && $width > 1280) continue;
            if ($width === null || $match[2] !== '' || !preg_match('~^[1-9][0-9]*$~D', $match[3])) return null;
            $count = (int)$match[3];
            if (isset($active[$width]) && $active[$width] !== $count) return null;
            $active[$width] = $count;
        }
        return $active === [] ? null : $active[max(array_keys($active))];
    }

    private static function weight(int $body, int $largest): string
    {
        return $largest === 0 ? '1' : sprintf('%.2F', 0.7 + $body / $largest);
    }

    private static function style(DOMElement $element, string $rules): void
    {
        $previous = rtrim($element->getAttribute('style'), " ;\n\r\t");
        $element->setAttribute('style', $previous === '' ? $rules : $previous.';'.$rules);
    }
}
