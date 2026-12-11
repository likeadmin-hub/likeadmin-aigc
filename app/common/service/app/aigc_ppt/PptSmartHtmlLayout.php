<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

use DOMDocument;
use DOMElement;

/** The deterministic box checks in Presenton's smart_slide_layout.py. */
final class PptSmartHtmlLayout
{
    private const MEDIA = ['canvas', 'img', 'svg', 'table', 'video'];
    private const NEGATIVE_CLASS = '~^-(?:m[trblxy]?|translate-[xy])-(?:\[|\d)~i';
    private const NEGATIVE_STYLE = '~(?:^|;)\s*(?:margin(?:-top|-right|-bottom|-left)?\s*:\s*-|transform\s*:[^;]*translate(?:X|Y|3d)?\([^)]*-)~i';
    private const NEGATIVE = 'Meaningful content uses a negative margin or translation that can overlap nearby content.';
    private const HIDDEN_TEXT = 'A nested container hides text overflow instead of fitting all text visibly.';
    private const INCOMPLETE_BOX = 'Absolutely positioned meaningful content is missing a complete pixel box; use flex/grid or provide left/top/width/height.';

    public static function validate(string $html, bool $acceptEquivalentCss = false): void
    {
        [, $root] = self::parse($html);
        self::validateChildren($root, [1280.0, 720.0], $acceptEquivalentCss);
    }

    /** Reflow only the model-authored elements that fail a supported geometry rule. */
    public static function reflowGenerated(string $html): string
    {
        [$document, $root] = self::parse($html);
        self::validateChildren($root, [1280.0, 720.0], true, true);
        $result = $document->saveHTML($root);
        if ($result === false) throw new PptSmartValidation('slide_structure', 'The model returned an invalid Smart slide');
        self::validate($result, true);
        return $result;
    }

    private static function parse(string $html): array
    {
        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $root = $document->getElementsByTagName('section')->item(0);
        if (!$root instanceof DOMElement) throw new PptSmartValidation('slide_structure', 'The model returned an invalid Smart slide');
        return [$document, $root];
    }

    private static function validateChildren(DOMElement $parent, array $parentSize, bool $acceptEquivalentCss, bool $reflow = false): void
    {
        $siblings = [];
        foreach ($parent->childNodes as $node) {
            if (!$node instanceof DOMElement || in_array($node->tagName, ['script','style'], true) || self::decorative($node)) continue;
            $text = self::visibleText($node, $acceptEquivalentCss);
            $meaningful = $text !== '' || self::hasMedia($node, $acceptEquivalentCss);
            do {
                $classes = preg_split('/\s+/', trim($node->getAttribute('class')));
                $style = $node->getAttribute('style');
                $styles = self::styles($style, false);
                $fixed = in_array('fixed', $classes, true) || ($styles['position'] ?? '') === 'fixed';
                $positioned = $fixed || in_array('absolute', $classes, true) || ($styles['position'] ?? '') === 'absolute';
                $equivalent = $acceptEquivalentCss && (!$positioned || (!$fixed && self::explicitContainingBlock($parent)));
                if ($equivalent) $styles = self::styles($style, true);
                $size = [
                    self::size('width', 'w-full', $classes, $styles, $parentSize[0], $equivalent),
                    self::size('height', 'h-full', $classes, $styles, $parentSize[1], $equivalent),
                ];
                $issue = null;
                if ($meaningful && (preg_grep(self::NEGATIVE_CLASS, $classes) || preg_match(self::NEGATIVE_STYLE, $style))) {
                    $issue = self::NEGATIVE;
                } elseif ($text !== '' && (in_array('overflow-hidden', $classes, true) || ($styles['overflow'] ?? '') === 'hidden')) {
                    $issue = self::HIDDEN_TEXT;
                }
                if ($meaningful && $positioned) {
                    [$left,$width] = self::axis('left', 'right', $size[0], $parentSize[0], $classes, $styles, $equivalent);
                    [$top,$height] = self::axis('top', 'bottom', $size[1], $parentSize[1], $classes, $styles, $equivalent);
                    if (in_array(null, [$left,$top,$width,$height], true)) {
                        if ($width !== null && $width > 1281 || $height !== null && $height > 721) {
                            throw new PptSmartValidation('slide_overflow', 'Positioned meaningful content crosses the slide or container boundary.');
                        }
                        $issue ??= self::INCOMPLETE_BOX;
                    } elseif ($issue === null || $reflow) {
                        $rect = self::positionedBounds($left, $top, $width, $height, $parentSize, $siblings);
                    }
                }
                if ($issue !== null && (!$reflow || !self::reflowElement($node, $issue, $classes, $style))) {
                    throw new PptSmartValidation('slide_overflow', $issue);
                }
            } while ($issue !== null);
            if ($meaningful && $positioned) $siblings[] = $rect;
            // Reflow may change the outer SVG box, but never its drawing internals.
            self::validateChildren($node, $size, $acceptEquivalentCss, $reflow && strtolower($node->tagName) !== 'svg');
        }
    }

    private static function positionedBounds(float $left, float $top, float $width, float $height, array $parentSize, array $siblings): array
    {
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
        return [$left,$top,$right,$bottom];
    }

    private static function reflowElement(DOMElement $node, string $issue, array $classes, string $style): bool
    {
        $classPattern = match ($issue) {
            self::NEGATIVE => self::NEGATIVE_CLASS,
            self::HIDDEN_TEXT => '~^(?:overflow-hidden|(?:max-)?h-(?:\[.*\]|\d+(?:\.5)?|full|screen))$~i',
            self::INCOMPLETE_BOX => '~^(?:absolute|fixed|(?:-?(?:inset(?:-[xy])?|left|right|top|bottom|start|end|translate-[xy]))-.+)$~i',
        };
        $newClasses = array_values(preg_grep($classPattern, $classes, PREG_GREP_INVERT));
        if ($issue === self::INCOMPLETE_BOX && !in_array('relative', $newClasses, true)) $newClasses[] = 'relative';

        $stylePattern = match ($issue) {
            self::NEGATIVE => '~^\s*margin(?:-top|-right|-bottom|-left)?\s*:\s*-~i',
            self::HIDDEN_TEXT => '~^\s*(?:overflow\s*:\s*hidden\b|(?:max-)?height\s*:)~i',
            self::INCOMPLETE_BOX => '~^\s*(?:position|inset(?:-[a-z-]+)?|left|right|top|bottom|translate)\s*:~i',
        };
        $newStyle = implode(';', preg_grep($stylePattern, explode(';', $style), PREG_GREP_INVERT));
        if ($issue !== self::HIDDEN_TEXT) {
            // Preserve rotations, scales, and other graphics effects in a compound transform.
            $newStyle = preg_replace_callback('~((?:^|;)\s*transform\s*:\s*)([^;]+)~i', static function (array $part) use ($issue): string {
                $transform = preg_replace_callback('~\btranslate(?:[xyz]|3d)?\([^)]*\)~i', static fn(array $translation): string =>
                    $issue === self::INCOMPLETE_BOX || preg_match('~(?:\(|,\s*)-~', $translation[0]) ? '' : $translation[0], $part[2]);
                return $part[1].trim($transform);
            }, $newStyle);
        }

        if ($classes === $newClasses && $style === $newStyle) return false;
        $node->setAttribute('class', implode(' ', $newClasses));
        if (trim($newStyle) === '') $node->removeAttribute('style');
        else $node->setAttribute('style', $newStyle);
        return true;
    }

    private static function decorative(DOMElement $node): bool
    {
        return strtolower($node->getAttribute('aria-hidden')) === 'true'
            || strtolower($node->getAttribute('data-decorative')) === 'true';
    }

    private static function explicitContainingBlock(DOMElement $node): bool
    {
        $styles = self::styles($node->getAttribute('style'), false);
        $positioned = ['relative', 'absolute', 'fixed', 'sticky'];
        if (isset($styles['position'])) return in_array($styles['position'], $positioned, true);
        return (bool)array_intersect($positioned, preg_split('/\s+/', trim($node->getAttribute('class'))));
    }

    private static function hasMedia(DOMElement $node, bool $ignoreDecorative): bool
    {
        if (in_array($node->tagName, self::MEDIA, true)) return true;
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMElement && (!$ignoreDecorative || !self::decorative($child))
                && self::hasMedia($child, $ignoreDecorative)) return true;
        }
        return false;
    }

    private static function visibleText(DOMElement $node, bool $ignoreDecorative): string
    {
        $text = '';
        foreach ($node->childNodes as $child) {
            if ($child->nodeType === XML_TEXT_NODE) $text .= ' '.$child->nodeValue;
            elseif ($child instanceof DOMElement && !in_array($child->tagName, ['script','style'], true)
                && (!$ignoreDecorative || !self::decorative($child))) $text .= ' '.self::visibleText($child, $ignoreDecorative);
        }
        return trim($text);
    }

    private static function styles(string $style, bool $acceptEquivalentCss): array
    {
        preg_match_all('~(?:^|;)\s*(left|right|top|bottom|width|height|position|overflow|inset)\s*:\s*([^;]+)~i', $style, $rules, PREG_SET_ORDER);
        $styles = [];
        foreach ($rules as $rule) {
            $property = strtolower($rule[1]);
            $value = strtolower(trim($rule[2]));
            if ($property !== 'inset') {
                $styles[$property] = $value;
            } elseif ($acceptEquivalentCss) {
                // Only expand explicit CSS lengths. Unknown expressions stay unknown.
                $edges = preg_split('/\s+/', $value);
                if (count($edges) > 4) $edges = [$value];
                $styles['top'] = $edges[0];
                $styles['right'] = $edges[1] ?? $edges[0];
                $styles['bottom'] = $edges[2] ?? $edges[0];
                $styles['left'] = $edges[3] ?? $styles['right'];
            }
        }
        return $styles;
    }

    private static function size(string $property, string $fill, array $classes, array $styles, ?float $available, bool $acceptEquivalentCss): ?float
    {
        if (in_array($fill, $classes, true) && (!$acceptEquivalentCss || !isset($styles[$property]))) return $available;
        return self::dimension($property, $classes, $styles, $available, $acceptEquivalentCss);
    }

    private static function axis(string $start, string $end, ?float $size, ?float $available, array $classes, array $styles, bool $acceptEquivalentCss): array
    {
        $leading = self::edge($start, $classes, $styles, $available, $acceptEquivalentCss);
        $trailing = self::edge($end, $classes, $styles, $available, $acceptEquivalentCss);
        if ($available !== null && $trailing !== null) {
            if ($size === null && $leading !== null) $size = $available - $leading - $trailing;
            if ($leading === null && $size !== null) $leading = $available - $trailing - $size;
        }
        return [$leading, $size];
    }

    private static function edge(string $property, array $classes, array $styles, ?float $available, bool $acceptEquivalentCss): ?float
    {
        if (!$acceptEquivalentCss && (in_array('inset-0', $classes, true) || in_array($property.'-0', $classes, true))) return 0.0;
        $coordinate = self::dimension($property, $classes, $styles, $available, $acceptEquivalentCss);
        if (!$acceptEquivalentCss || $coordinate !== null || isset($styles[$property])) return $coordinate;

        $axis = in_array($property, ['left', 'right'], true) ? 'x' : 'y';
        return self::dimension('inset-'.$axis, $classes, [], $available, true)
            ?? self::dimension('inset', $classes, [], $available, true);
    }

    private static function dimension(string $property, array $classes, array $styles, ?float $available, bool $acceptEquivalentCss): ?float
    {
        if (preg_match('~^(-?\d+(?:\.\d+)?)px$~i', $styles[$property] ?? '', $value)) return (float)$value[1];
        if ($acceptEquivalentCss && isset($styles[$property])) return self::length($styles[$property], $available);
        $property = ['width'=>'w','height'=>'h'][$property] ?? $property;
        foreach ($classes as $class) {
            if (preg_match('~^'.$property.'-\[(-?\d+(?:\.\d+)?)px\]$~i', $class, $value)) return (float)$value[1];
            if (preg_match('~^'.$property.'-(\d+(?:\.5)?)$~i', $class, $value)) return 4 * (float)$value[1];
            if ($acceptEquivalentCss && preg_match('~^'.$property.'-\[([^\]]+)\]$~i', $class, $value)) {
                return self::length($value[1], $available);
            }
        }
        return null;
    }

    private static function length(string $value, ?float $available): ?float
    {
        if ($value === '0') return 0.0;
        if ($available !== null && preg_match('~^(-?\d+(?:\.\d+)?)%$~', $value, $match)) {
            return $available * (float)$match[1] / 100;
        }
        return null;
    }
}
