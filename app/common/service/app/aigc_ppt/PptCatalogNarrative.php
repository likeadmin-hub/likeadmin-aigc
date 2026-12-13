<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

/** Bind explanatory text to the data or numbered action in the same authored component. */
final class PptCatalogNarrative
{
    /** A rejected or empty note may use the page's own source, never an unrelated row or example. */
    public static function completePage(array $page, array $outline, string $source, array $passages, bool $legacy = false): array
    {
        if (empty($page['presenton_layout']) || !empty($page['object_edits'])) return $page;
        $page['presenton_layout'] = PptCatalogFit::fitHeadings($page['presenton_layout']);
        if (!$passages || !$outline) return $page;
        $summary = trim($outline['summary'] ?? '');
        $title = trim($outline['title'] ?? '');
        if (($outline['layout'] ?? $page['layout'] ?? '') === 'cover') {
            $page['presenton_layout'] = PptCatalogFit::coverSubtitle($page['presenton_layout'], $title, $source);
        }
        if ($steps = PptCatalogFit::steps($outline, $passages)) {
            if ($legacy) self::bindSteps($page['presenton_layout'], $outline, $passages, $steps);
            $page['presenton_layout'] = PptCatalogFit::sparseSteps($page['presenton_layout']);
        }
        if ($summary === '') return $page;
        $existing = trim($page['notes'] ?? '');
        $lines = [];
        // Only read a table when this specific page contains its full header and
        // rows. Do not select an arbitrary table from the rest of the document.
        if (str_contains($summary, '|') || str_contains($summary, "\t")) {
            $local = PptStandardEvidence::tables($summary);
            if (count($local) !== 1 || !in_array($local[0], PptStandardEvidence::tables($source), true)) return $page;
            $rows = $local[0];
            $header = array_shift($rows);
            // A bare list of row labels is not a usable data-page note.
            if ($existing !== '' && $existing !== implode("\n", array_column($rows, 0))) return $page;
            foreach ($rows as $row) {
                $facts = [];
                foreach (array_slice($row, 1, null, true) as $i=>$value) {
                    if ($value !== '' && ($header[$i] ?? '') !== '') $facts[] = $header[$i].' '.$value;
                }
                if ($facts && $row[0] !== '') $lines[] = $row[0].' — '.implode(' · ', $facts);
            }
        } else {
            if ($existing !== '') return $page;
            foreach (preg_split('/\R/u', $summary) as $line) {
                $line = trim(preg_replace('/^\s*[-*+]\s+/u', '', $line));
                if ($line !== '' && $line !== $title && in_array($line, $passages, true)) $lines[] = $line;
            }
        }
        $note = implode("\n", array_unique($lines));
        if ($note !== '' && mb_strlen($note) <= 500) $page['notes'] = $note;
        return $page;
    }

    public static function finish(array $layout, array $outline, string $source, array $passages): array
    {
        $layout = self::orderSurfaces($layout);
        if (!$passages) return $layout;
        // Markdown belongs in the outline. Native text boxes need plain labels.
        $tableRows = [];
        foreach (PptStandardEvidence::tables($source) as $table) {
            foreach ($table as $row) $tableRows[implode("\t", $row)] = implode(' · ', $row);
        }
        if ($tableRows) self::walk($layout, static function (array &$node) use ($tableRows): void {
            if (($node['type'] ?? '') !== 'text' || !empty($node['decorative'])) return;
            $text = trim(implode('', array_column($node['runs'] ?? [], 'text')));
            if (!preg_match('/^\|(.+)\|$/uD', $text, $match)) return;
            $cells = array_map('trim', explode('|', $match[1]));
            $plain = $tableRows[implode("\t", $cells)] ?? '';
            if ($plain !== '') self::write($node, $plain);
        });
        self::restoreBoundMeasures($layout, $outline, $source);
        $steps = PptCatalogFit::steps($outline, $passages);
        if ($steps) self::bindSteps($layout, $outline, $passages, $steps);
        $charts = [];
        self::walk($layout, static function (array &$node) use (&$charts): void {
            if (($node['type'] ?? '') === 'chart' && !empty($node['series'])) $charts[] = $node;
        });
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

    /** Full-width opaque background bands must paint below the editable components they span. */
    private static function orderSurfaces(array $layout): array
    {
        $components = $layout['components'] ?? [];
        $firstContent = null;
        foreach ($components as $index=>$component) {
            $editable = false;
            self::walk($component, static function (array &$node) use (&$editable): void {
                if (empty($node['decorative']) && in_array($node['type'] ?? '', ['text','text-list','chart','table','infographic'], true)) $editable = true;
            });
            if ($editable) { $firstContent ??= $index; continue; }
            if ($firstContent === null || count($component['elements'] ?? []) !== 1) continue;
            $layer = $component['elements'][0];
            if (empty($layer['decorative']) || !preg_match('/(?:band|background|backdrop)(?:_|$)/i', $component['id'] ?? '')
                || abs(($component['position']['x'] ?? 0) + ($layer['position']['x'] ?? 0)) > 1
                || ($layer['size']['width'] ?? 0) < 1279 || ($layer['size']['height'] ?? 0) < 1) continue;
            array_splice($components, $index, 1);
            array_splice($components, $firstContent++, 0, [$component]);
        }
        if (isset($layout['components'])) $layout['components'] = $components;
        return $layout;
    }

    /** Recover a panel only when its heading identifies one complete row or column in the source. */
    private static function restoreBoundMeasures(array &$layout, array $outline, string $source): void
    {
        $table = PptStandardEvidence::catalogTable(($outline['title'] ?? '')."\n".($outline['summary'] ?? ''), $source);
        if (!$table) return;
        $key = static fn(string $v): string => mb_strtolower((string)preg_replace('/[（(][^()（）]+[）)]$|[\s\p{Z}]+/u', '', trim($v)));
        $facts = [];
        foreach ([$table, array_map(null, ...$table)] as $matrix) {
            $categories = array_slice($matrix[0], 1);
            foreach (array_slice($matrix, 1) as $row) {
                $chart = PptStandardEvidence::sourceSeries([$row[0]], $categories, $source);
                if (!$chart) continue;
                $facts[$key($row[0])][] = $chart;
            }
        }
        self::walk($layout, static function (array &$node) use ($facts, $key): void {
            $indices = [];
            foreach ($node['children'] ?? [] as $i=>$child) {
                if (($child['type'] ?? '') === 'chart') $indices['chart'] = $i;
                if (($child['type'] ?? '') !== 'text' || !empty($child['decorative'])) continue;
                $name = $child['name'] ?? '';
                if (preg_match('/(?:^|_)(?:metric|value)$/i', $name)) $indices['metric'] = $i;
                elseif ($role = self::role($child)) $indices[$role] = $i;
            }
            if (!isset($indices['heading']) || (!isset($indices['metric']) && !isset($indices['chart']))) return;
            $nodes = &$node['children'];
            $heading = implode('', array_column($nodes[$indices['heading']]['runs'] ?? [], 'text'));
            $match = $facts[$key($heading)] ?? [];
            if (count($match) !== 1) return;
            $chart = $match[0];
            if (isset($indices['chart'])) {
                $target = &$nodes[$indices['chart']];
                if (!empty($target['series']) || !in_array($target['chart_type'] ?? '', ['bar','horizontal_bar','line','area','stacked_bar'], true)) return;
                $target['categories'] = $chart['categories'];
                $target['series'] = $chart['series'];
                $target['title'] = $chart['label'];
            }
            if (isset($indices['metric'], $indices['description'])) {
                $series = $chart['series'][0];
                $han = preg_match('/\p{Han}/u', $series['name'].implode('', $chart['categories']));
                $details = [];
                foreach ($chart['categories'] as $i=>$category) $details[] = $category.($han ? '为' : ' ').$series['values'][$i];
                self::write($nodes[$indices['heading']], $series['name']);
                self::write($nodes[$indices['metric']], implode(' / ', $series['values']));
                self::write($nodes[$indices['description']], implode($han ? '，' : ', ', $details).($han ? '。' : '.'));
            }
        });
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

    private static function bindSteps(array &$layout, array $outline, array $passages, array $steps): void
    {
        $roles = ['heading'=>0, 'description'=>0];
        self::walk($layout, static function (array &$node) use (&$roles): void {
            if (($node['type'] ?? '') !== 'text' || !empty($node['decorative'])) return;
            if (preg_match('/^(?:step|stage)_(heading|description)$/i', $node['name'] ?? '', $m)) ++$roles[strtolower($m[1])];
        });
        if (count($steps) !== $roles['heading'] || ($roles['description'] && $roles['description'] !== $roles['heading'])) return;
        $actions = self::actionCopy($steps, $passages, $outline);
        if (!$actions) return;
        $index = ['heading'=>0, 'description'=>0];
        self::walk($layout, static function (array &$node) use (&$index, $actions): void {
            if (($node['type'] ?? '') !== 'text' || !empty($node['decorative'])) return;
            $name = $node['name'] ?? '';
            if (preg_match('/^(?:step|stage)_(heading|description)$/i', $name, $m)) {
                $role = strtolower($m[1]);
                $value = $actions[$index[$role]++][$role];
            } elseif (preg_match('/^(?:intro_description|introduction)$/i', $name)) {
                $value = $actions[0]['source'];
            } else return;
            if ($value === '') {
                // Keep the template's editable text object and styling.
                if (!isset($node['runs'])) return;
                foreach ($node['runs'] as &$run) $run['text'] = '';
                unset($run);
            } else self::write($node, $value);
        });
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
        if ($list === '') return [];
        $prefix = preg_split('/[：:]/u', $list, 2)[0];
        $prefix = preg_replace('/[一二三四五六七八九十两\d]+(?:项|項|个|個)(?=工作|任务|举措|事项)/u', '的', $prefix);
        $label = trim($outline['title'] ?? '');
        $compact = $label !== '' && $label === trim($prefix);
        $used = [];
        $result = [];
        foreach ($steps as $step) {
            $detail = $compact ? '' : $prefix.(preg_match('/\p{Han}/u', $prefix) ? '：'.$step.'。' : ': '.$step.'.');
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
            $result[] = ['heading'=>$step,'description'=>$detail,'source'=>$compact ? '' : $list];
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
