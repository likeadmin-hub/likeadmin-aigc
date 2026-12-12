<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

/** Bind reviewed data pages to compatible slots in the selected template. */
final class PptStandardDataPlan
{
    public static function apply(array $plan, array $profiles, array $outline, string $source, array $options): array
    {
        $available = [];
        $text = null;
        foreach ($profiles as $profile) {
            if (isset($profile['role']) && $profile['role'] !== 'content') continue;
            $kind = $profile['layout'];
            if ($kind === 'list' && empty($profile['images']) && empty($profile['assets'])) $text ??= $profile;
            if ($kind === 'table') $available['table'] ??= $profile;
            if ($kind !== 'chart') continue;
            $charts = array_values(array_filter($profile['fields'] ?? [], static fn(array $f): bool => $f['type'] === 'chart'));
            // One comparison uses one axis. A scatter, pie or dashboard needs additional semantics.
            if ($charts && (count($charts) !== 1 || !in_array($charts[0]['chart_type'], ['bar','horizontal_bar','line','area'], true))) continue;
            if (!isset($available['chart']) || in_array($charts[0]['chart_type'] ?? '', ['bar','horizontal_bar'], true)) {
                $available['chart'] = $profile;
            }
        }
        $seen = [];
        $tableCandidates = [];
        $skip = (int)!empty($options['include_title']) + ($options['toc_count'] ?? (int)!empty($options['include_toc']));
        foreach ($outline as $page=>$row) {
            if ($page < $skip) continue;
            $evidence = $source."\n".($options['standard_run']['reviewed_edits'][$page] ?? '');
            $data = PptStandardEvidence::exhibits($row, $evidence);
            if (!isset($plan[$page]['role'])) {
                foreach (['chart','table'] as $kind) {
                    if (!PptStandardEvidence::nativeExhibit($data, $kind)) $data[$kind] = [];
                }
            }
            // An unrelated table elsewhere in the document cannot supply a data slot on this page.
            $chosen = $plan[$page]['layout'];
            if ($text && in_array($chosen, ['chart','table'], true) && !$data[$chosen] && PptStandardEvidence::hasSourceTable($evidence)) {
                $plan[$page] = $text;
            }
            if (!$data['chart'] && !$data['table']) continue;
            $chartKey = serialize($data['chart']);
            $drawChart = $data['chart'] && isset($available['chart']) && !isset($seen[$chartKey]);
            if ($drawChart) {
                $plan[$page] = $available['chart'];
                $seen[$chartKey] = true;
            }
            if ($data['table'] && isset($available['table'])) {
                $tableCandidates[serialize($data['table'])][] = ['page'=>$page, 'has_chart'=>$drawChart];
            }
        }
        $assignedTable = false;
        foreach ($tableCandidates as $pages) {
            // Preserve each distinct comparison. Prefer an overview or a later repeat for the whole table.
            foreach ($pages as $candidate) {
                if ($candidate['has_chart']) continue;
                $plan[$candidate['page']] = $available['table'];
                $assignedTable = true;
                break;
            }
        }
        if (!$assignedTable && count($seen) > 1 && $tableCandidates) {
            $pages = end($tableCandidates);
            $plan[end($pages)['page']] = $available['table'];
        }
        return $plan;
    }
}
