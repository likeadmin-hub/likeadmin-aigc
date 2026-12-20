<?php

namespace app\common\service\app;

use app\common\model\app\App;
use app\common\service\membership\MembershipService;

class AppFrontendManifestService
{
    public static function tenantEntries(int $tenantId, string $terminal, int $userId = 0): array
    {
        $entries = AppRegistryService::frontendEntries($tenantId, $terminal);
        $appCodes = array_values(array_unique(array_filter(array_map(
            static fn(array $row): string => trim((string)($row['app_code'] ?? '')),
            $entries
        ))));
        $appMap = [];
        if ($appCodes) {
            foreach (App::whereIn('code', $appCodes)->field('code,name,description,cover,icon')->select()->toArray() as $row) {
                $appMap[(string)$row['code']] = $row;
            }
        }
        foreach ($entries as &$entry) {
            $appCode = trim((string)($entry['app_code'] ?? ''));
            if ($appCode === 'aigc_copywriting') {
                $target=$terminal==='pc'?'pc':'h5';
                $pages=[];
                foreach (\app\common\service\app\aigc_copywriting\CopywritingToolService::lists($tenantId,true,$target) as $tool) {
                    $pages[]=['name'=>$tool['name'],'path'=>$terminal==='pc'?'/app/aigc_copywriting/tool/'.$tool['tool_code']:'/apps/aigc_copywriting/pages/tool/index','query'=>$terminal==='pc'?[]:['code'=>$tool['tool_code']]];
                }
                $meta=(array)($entry['meta']??[]);$meta['pages']=array_merge((array)($meta['pages']??[]),$pages);$entry['meta']=$meta;
            }
            $meta = is_array($entry['meta'] ?? null) ? $entry['meta'] : [];
            $appRow = $appMap[$appCode] ?? [];
            $entry['description'] = trim((string)($meta['description'] ?? $appRow['description'] ?? ''));
            $entry['cover'] = trim((string)($meta['cover'] ?? $appRow['cover'] ?? ''));
            if ($terminal === 'pc' && $appCode !== '' && empty($meta['tool_category'])) {
                $manifestMeta = self::pcManifestMeta($appCode);
                if ($manifestMeta) {
                    $entry['meta'] = array_merge($manifestMeta, $meta);
                    if ($entry['description'] === '' && !empty($manifestMeta['description'])) {
                        $entry['description'] = trim((string)$manifestMeta['description']);
                    }
                }
            }
            $access = MembershipService::appAccess($tenantId, $userId, $appCode);
            $entry['need_membership'] = $access['need_membership'];
            $entry['membership_allowed'] = $access['allowed'];
            $entry['member_status'] = $access['member_status'];
        }
        return $entries;
    }

    public static function pcManifestMeta(string $appCode): array
    {
        static $cache = [];
        if (array_key_exists($appCode, $cache)) {
            return $cache[$appCode];
        }
        $path = AppRegistryService::manifestPath($appCode);
        if (!is_file($path)) {
            return $cache[$appCode] = [];
        }
        $decoded = json_decode((string)@file_get_contents($path), true);
        if (!is_array($decoded)) {
            return $cache[$appCode] = [];
        }
        foreach ((array)($decoded['frontend_entries'] ?? []) as $item) {
            if (($item['terminal'] ?? '') === 'pc' && is_array($item['meta'] ?? null)) {
                return $cache[$appCode] = $item['meta'];
            }
        }
        $fallback = [];
        if (!empty($decoded['tool_category']) && is_string($decoded['tool_category'])) {
            $fallback['tool_category'] = $decoded['tool_category'];
        }
        if (!empty($decoded['description']) && is_string($decoded['description'])) {
            $fallback['description'] = $decoded['description'];
        }
        return $cache[$appCode] = $fallback;
    }
}
