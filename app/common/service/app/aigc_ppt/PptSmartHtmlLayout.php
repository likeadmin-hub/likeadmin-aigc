<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

use DOMDocument;
use DOMElement;

/** The deterministic box checks in Presenton's smart_slide_layout.py. */
final class PptSmartHtmlLayout
{
    private const MEDIA = ['canvas', 'img', 'svg', 'table', 'video'];

    public static function validate(string $html): void
    {
        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $root = $document->getElementsByTagName('section')->item(0);
        if (!$root instanceof DOMElement) throw new PptSmartValidation('slide_structure', 'The model returned an invalid Smart slide');
        self::validateChildren($root, [1280.0, 720.0]);
    }

    private static function validateChildren(DOMElement $parent, array $parentSize): void
    {
        $siblings = [];
        foreach ($parent->childNodes as $node) {
            if (!$node instanceof DOMElement || in_array($node->tagName, ['script','style'], true)
                || strtolower($node->getAttribute('aria-hidden')) === 'true' || strtolower($node->getAttribute('data-decorative')) === 'true') continue;
            $classes = preg_split('/\s+/', trim($node->getAttribute('class')));
            $style = $node->getAttribute('style');
            preg_match_all('~(?:^|;)\s*(left|right|top|bottom|width|height|position|overflow)\s*:\s*([^;]+)~i', $style, $rules, PREG_SET_ORDER);
            $styles = [];
            foreach ($rules as $rule) $styles[strtolower($rule[1])] = strtolower(trim($rule[2]));
            $size = [
                in_array('w-full', $classes, true) ? $parentSize[0] : self::dimension('width', $classes, $styles),
                in_array('h-full', $classes, true) ? $parentSize[1] : self::dimension('height', $classes, $styles),
            ];
            $text = self::visibleText($node);
            $media = in_array($node->tagName, self::MEDIA, true);
            foreach (self::MEDIA as $tag) $media = $media || $node->getElementsByTagName($tag)->length > 0;
            if ($text !== '' || $media) {
                if (preg_match('~(?:^|\s)-(?:m[trblxy]?|translate-[xy])-(?:\[|\d)~i', $node->getAttribute('class'))
                    || preg_match('~(?:margin(?:-top|-right|-bottom|-left)?\s*:\s*-|transform\s*:[^;]*translate(?:X|Y|3d)?\([^)]*-)~i', $style)) {
                    throw new PptSmartValidation('slide_overflow', 'Meaningful content uses a negative margin or translation that can overlap nearby content.');
                }
                if ($text !== '' && (in_array('overflow-hidden', $classes, true) || ($styles['overflow'] ?? '') === 'hidden')) {
                    throw new PptSmartValidation('slide_overflow', 'A nested container hides text overflow instead of fitting all text visibly.');
                }
                if (array_intersect(['absolute','fixed'], $classes) || in_array($styles['position'] ?? '', ['absolute','fixed'], true)) {
                    [$left,$width] = self::axis('left', 'right', $size[0], $parentSize[0], $classes, $styles);
                    [$top,$height] = self::axis('top', 'bottom', $size[1], $parentSize[1], $classes, $styles);
                    if (in_array(null, [$left,$top,$width,$height], true)) {
                        throw new PptSmartValidation('slide_overflow', 'Absolutely positioned meaningful content is missing a complete pixel box; use flex/grid or provide left/top/width/height.');
                    }
                    if ($left < 0 || $top < 0 || $width <= 0 || $height <= 0) {
                        throw new PptSmartValidation('slide_overflow', 'Positioned meaningful content has invalid or off-canvas geometry.');
                    }
                    $right = $left + $width;
                    $bottom = $top + $height;
                    if (($parentSize[0] !== null && $right > $parentSize[0] + 1) || ($parentSize[1] !== null && $bottom > $parentSize[1] + 1)) {
                        throw new PptSmartValidation('slide_overflow', 'Positioned meaningful content crosses the slide or container boundary.');
                    }
                    foreach ($siblings as [$x,$y,$endX,$endY]) {
                        if (min($endX,$right) - max($x,$left) > 4 && min($endY,$bottom) - max($y,$top) > 4) {
                            throw new PptSmartValidation('slide_overflow', 'Absolutely positioned sibling content boxes overlap; reflow them with flex/grid and explicit gaps.');
                        }
                    }
                    $siblings[] = [$left,$top,$right,$bottom];
                }
            }
            self::validateChildren($node, $size);
        }
    }

    private static function visibleText(DOMElement $node): string
    {
        $text = '';
        foreach ($node->childNodes as $child) {
            if ($child->nodeType === XML_TEXT_NODE) $text .= ' '.$child->nodeValue;
            elseif ($child instanceof DOMElement && !in_array($child->tagName, ['script','style'], true)) $text .= ' '.self::visibleText($child);
        }
        return trim($text);
    }

    private static function axis(string $start, string $end, ?float $size, ?float $available, array $classes, array $styles): array
    {
        $leading = in_array('inset-0', $classes, true) || in_array($start.'-0', $classes, true) ? 0.0 : self::dimension($start, $classes, $styles);
        $trailing = in_array('inset-0', $classes, true) || in_array($end.'-0', $classes, true) ? 0.0 : self::dimension($end, $classes, $styles);
        if ($available !== null && $trailing !== null) {
            if ($size === null && $leading !== null) $size = $available - $leading - $trailing;
            if ($leading === null && $size !== null) $leading = $available - $trailing - $size;
        }
        return [$leading, $size];
    }

    private static function dimension(string $property, array $classes, array $styles): ?float
    {
        if (preg_match('~^(-?\d+(?:\.\d+)?)px$~i', $styles[$property] ?? '', $value)) return (float)$value[1];
        $property = ['width'=>'w','height'=>'h'][$property] ?? $property;
        foreach ($classes as $class) {
            if (preg_match('~^'.$property.'-\[(-?\d+(?:\.\d+)?)px\]$~i', $class, $value)) return (float)$value[1];
            if (preg_match('~^'.$property.'-(\d+(?:\.5)?)$~i', $class, $value)) return 4 * (float)$value[1];
        }
        return null;
    }
}
