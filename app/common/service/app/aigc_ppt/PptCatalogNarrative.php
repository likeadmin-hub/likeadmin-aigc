<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

/** Bind explanatory text to the data or numbered action in the same authored component. */
final class PptCatalogNarrative
{
    public static function finish(array $layout, array $outline, string $source, array $passages): array
    {
        if (!$passages) return $layout;
        $steps = PptCatalogFit::steps($outline, $passages);
        $charts = [];
        $roles = ['heading'=>0,'description'=>0];
        $inspect = static function (array &$node) use (&$charts, &$roles): void {
            if (($node['type'] ?? '') === 'chart' && !empty($node['series'])) $charts[] = $node;
            if (($node['type'] ?? '') === 'text' && preg_match('/^(?:step|stage)_(heading|description)$/i', $node['name'] ?? '', $m)) ++$roles[$m[1]];
        };
        self::walk($layout, $inspect);
        if ($steps && count($steps) === $roles['heading'] && count($steps) === $roles['description']) {
            $actions = self::actionCopy($steps, $passages, $outline);
            $index = ['heading'=>0,'description'=>0];
            self::walk($layout, static function (array &$node) use (&$index, $actions): void {
                $name = $node['name'] ?? '';
                if (($node['type'] ?? '') !== 'text') return;
                if (preg_match('/^(?:step|stage)_(heading|description)$/i', $name, $m)) {
                    $role = $m[1];
                    self::write($node, $actions[$index[$role]++][$role]);
                } elseif (preg_match('/^(?:intro_description|introduction)$/i', $name)) {
                    self::write($node, $actions[0]['source']);
                }
            });
        }
        if (!$charts) return $layout;
        $captions = [];
        foreach ($charts as $chart) {
            $captions[] = self::captions($chart, $source);
        }
        if (count($charts) === 1 && $captions[0]) {
            self::walk($layout, static function (array &$node) use ($captions): void {
                $children = $node['children'] ?? [];
                if (count($children) < 2 || !in_array($node['type'] ?? '', ['flex','grid'], true)) return;
                foreach ($children as $child) if (!self::captionPair($child)) return;
                $items = [];
                foreach ($children as $i=>$child) {
                    if (!isset($captions[0][$i])) break;
                    self::writePair($child, $captions[0][$i]);
                    $items[] = $child;
                }
                $node['children'] = $items;
            });
        }
        // In a comparison panel the local chart, not the order of a table elsewhere on the slide,
        // identifies which values belong to that panel's own heading and description.
        self::walk($layout, static function (array &$node) use ($source): void {
            $children = $node['children'] ?? [];
            $direct = array_values(array_filter($children, static fn(array $c): bool => ($c['type'] ?? '') === 'chart'));
            if (count($direct) !== 1 || count($direct[0]['series'] ?? []) !== 1 || !self::captionPair($node, true)) return;
            $facts = self::captions($direct[0], $source);
            if (count($facts) === 1) self::writePair($node, $facts[0]);
        });
        return $layout;
    }

    private static function captions(array $chart, string $source): array
    {
        $labels = $chart['categories'];
        $captions = [];
        foreach ($chart['series'] as $series) {
            $name = $series['name'];
            $verified = PptStandardEvidence::sourceSeries([$name], $labels, $source);
            if (!$verified || array_map('floatval', $series['values']) !== $verified['series'][0]['values']) continue;
            $han = preg_match('/\p{Han}/u', $name.implode('', $labels));
            $parts = [];
            foreach ($labels as $index=>$label) $parts[] = $label.($han ? '为' : ' ').$series['values'][$index];
            $captions[] = ['heading'=>$name, 'description'=>$name.($han ? '：' : ': ').implode($han ? '，' : ', ', $parts).($han ? '。' : '.')];
        }
        return $captions;
    }

    private static function actionCopy(array $steps, array $passages, array $outline): array
    {
        $list = '';
        foreach ($passages as $p) {
            if (str_contains($outline['summary'] ?? '', $p) && str_contains($p, $steps[0]) && str_contains($p, end($steps))) {
                $list = $p;
                break;
            }
        }
        $prefix = preg_split('/[：:]/u', $list, 2)[0];
        $prefix = preg_replace('/[一二三四五六七八九十两\d]+(?:项|項|个|個)(?=工作|任务|举措|事项)/u', '的', $prefix);
        $used = [];
        $result = [];
        foreach ($steps as $step) {
            $detail = $prefix.(preg_match('/\p{Han}/u', $prefix) ? '：'.$step.'。' : ': '.$step.'.');
            // Keep a directly related historical condition when the material supplies one.
            $best = 0;
            foreach ($passages as $p) {
                if (isset($used[$p]) || $p === $list || str_contains($p, ' · ') || !preg_match('/[。.!！]$/u', $p)) continue;
                $matches = [];
                preg_match_all('/(?=(\p{Han}{3}))|\b([a-z]{4,})\b/iu', $step, $matches);
                $hits = 0;
                foreach (array_unique([...$matches[1],...$matches[2]]) as $part) if ($part !== '' && mb_stripos($p, $part) !== false) ++$hits;
                if ($hits > $best) { $detail = $p; $best = $hits; }
            }
            $used[$detail] = true;
            $result[] = ['heading'=>$step,'description'=>$detail,'source'=>$list];
        }
        return $result;
    }

    private static function captionPair(array $node, bool $allowChart = false): bool
    {
        $roles = [];
        self::walk($node, static function (array &$n) use (&$roles, $allowChart): void {
            if (!empty($n['decorative'])) return;
            $type = $n['type'] ?? '';
            if ($type === 'text') $roles[] = self::role($n);
            elseif (in_array($type,['table','text-list','infographic','image'], true) || ($type === 'chart' && !$allowChart)) $roles[] = '';
        });
        sort($roles);
        return $roles === ['description','heading'];
    }

    private static function role(array $node): string
    {
        $name = $node['name'] ?? '';
        if (preg_match('/heading|label|title/i', $name)) return 'heading';
        return preg_match('/description|detail|body/i', $name) ? 'description' : '';
    }

    private static function writePair(array &$node, array $pair): void
    {
        self::walk($node, static function (array &$n) use ($pair): void {
            if (($n['type'] ?? '') === 'text' && empty($n['decorative'])) self::write($n, $pair[self::role($n)] ?? '');
        });
    }

    private static function write(array &$node, string $text): void
    {
        if ($text !== '' && mb_strlen($text) <= ($node['max_length'] ?? 120)) $node['runs'] = [array_replace($node['runs'][0] ?? [], ['text'=>$text])];
    }

    private static function walk(array &$node, callable $visit): void
    {
        $visit($node);
        foreach (['components','elements','children'] as $key) {
            if (isset($node[$key])) foreach ($node[$key] as &$child) self::walk($child, $visit);
            unset($child);
        }
        if (isset($node['child'])) self::walk($node['child'], $visit);
    }
}
