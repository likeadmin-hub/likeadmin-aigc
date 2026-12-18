<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_canvas;

/**
 * Agent canvas edits as replayable patches.
 *
 * The Agent writes to the project server-side while the user keeps editing in
 * the browser. Instead of rejecting every browser save that is only behind the
 * Agent, the save replays the Agent's own recorded edits on top of it. Only
 * Agent-made changes are replayed; user content is never rebased.
 */
final class CanvasAgentPatch
{
    public const KEEP = 60;

    /** Node additions, Agent-changed node fields and edge additions between two graph states. */
    public static function diff(array $beforeNodes, array $afterNodes, array $beforeEdges, array $afterEdges, string $pageId): array
    {
        $old = [];
        foreach ($beforeNodes as $node) if (is_array($node) && isset($node['id'])) $old[(string)$node['id']] = $node;
        $ops = [];
        foreach ($afterNodes as $node) {
            if (!is_array($node) || !isset($node['id'])) continue;
            $id = (string)$node['id'];
            if (!isset($old[$id])) { $ops[] = ['op' => 'add_node', 'page_id' => $pageId, 'node' => $node]; continue; }
            $set = [];
            if (($node['position'] ?? null) !== ($old[$id]['position'] ?? null)) $set['position'] = $node['position'] ?? null;
            $meta = [];
            foreach ((array)($node['metadata'] ?? []) as $key => $value) {
                if (!array_key_exists($key, (array)($old[$id]['metadata'] ?? [])) || $old[$id]['metadata'][$key] !== $value) $meta[$key] = $value;
            }
            if ($meta) $set['metadata'] = $meta;
            if ($set) $ops[] = ['op' => 'set_node', 'node_id' => $id] + $set;
        }
        $edgeIds = array_flip(array_map(static fn($e) => (string)($e['id'] ?? ''), $beforeEdges));
        foreach ($afterEdges as $edge) {
            if (is_array($edge) && !isset($edgeIds[(string)($edge['id'] ?? '')])) $ops[] = ['op' => 'add_edge', 'edge' => $edge];
        }
        return $ops;
    }

    public static function record(array $patches, int $revision, array $ops): array
    {
        $patches[] = ['rev' => $revision, 'ops' => $ops];
        return array_slice(array_values(array_filter($patches, 'is_array')), -self::KEEP);
    }

    /**
     * Replay the Agent patches newer than the browser's base onto its save.
     * Returns null when the chain is incomplete (trimmed or an unrecorded
     * revision bump); the caller must then keep rejecting the save.
     *
     * @return array{nodes:array,edges:array,pages:?array}|null
     */
    public static function replay(array $patches, int $baseRevision, int $targetRevision, array $nodes, array $edges, ?array $pages): ?array
    {
        $byRev = [];
        foreach ($patches as $patch) if (is_array($patch) && isset($patch['rev'])) $byRev[(int)$patch['rev']] = (array)($patch['ops'] ?? []);
        for ($rev = $baseRevision + 1; $rev <= $targetRevision; $rev++) {
            if (!array_key_exists($rev, $byRev)) return null;
        }
        for ($rev = $baseRevision + 1; $rev <= $targetRevision; $rev++) {
            foreach ($byRev[$rev] as $op) {
                $index = [];
                foreach ($nodes as $i => $node) $index[(string)($node['id'] ?? '')] = $i;
                $kind = (string)($op['op'] ?? '');
                if ($kind === 'add_node') {
                    $node = (array)($op['node'] ?? []);
                    $id = (string)($node['id'] ?? '');
                    if ($id === '' || isset($index[$id])) continue;
                    if ($pages !== null) {
                        $pageIndex = array_search((string)($op['page_id'] ?? ''), array_column($pages, 'id'), true);
                        // The user removed the page: the result stays in the conversation only.
                        if ($pageIndex === false) continue;
                        if (!in_array($id, $pages[$pageIndex]['nodeIds'] ?? [], true)) $pages[$pageIndex]['nodeIds'][] = $id;
                    }
                    $nodes[] = $node;
                } elseif ($kind === 'set_node') {
                    $id = (string)($op['node_id'] ?? '');
                    // The user deleted this node after it was shown; keep the deletion.
                    if (!isset($index[$id])) continue;
                    $i = $index[$id];
                    if (array_key_exists('position', $op)) $nodes[$i]['position'] = $op['position'];
                    foreach ((array)($op['metadata'] ?? []) as $key => $value) $nodes[$i]['metadata'][$key] = $value;
                } elseif ($kind === 'add_edge') {
                    $edge = (array)($op['edge'] ?? []);
                    $from = (string)($edge['fromNodeId'] ?? $edge['source'] ?? '');
                    $to = (string)($edge['toNodeId'] ?? $edge['target'] ?? '');
                    if (!isset($index[$from], $index[$to])) continue;
                    if (in_array((string)($edge['id'] ?? ''), array_map(static fn($e) => (string)($e['id'] ?? ''), $edges), true)) continue;
                    $edges[] = $edge;
                }
            }
        }
        return ['nodes' => $nodes, 'edges' => $edges, 'pages' => $pages];
    }
}
