<?php

namespace app\common\service\decorate;

use app\common\model\article\Article;
use app\common\model\ai\AiAppTask;
use app\common\model\app\aigc_digital_human\AigcDigitalHumanAvatar;
use app\common\model\app\aigc_digital_human\AigcDigitalHumanVoice;
use app\common\model\user\User;
use app\common\service\app\AppDisplayConfigService;
use app\common\service\app\AppFrontendManifestService;
use app\common\service\app\TenantToolCatalogue;
use app\common\service\case_gallery\CaseGalleryService;
use app\common\service\case_gallery\CaseRemixTemplates;
use app\common\service\membership\MembershipService;
use app\common\service\distribution\DistributionService;

class DecorateDataSourceService
{
    public static function catalog(int $tenantId): array
    {
        return [
            ['key' => 'article', 'name' => '文章资讯', 'terminal' => ['mobile', 'pc'], 'params' => ['limit', 'sort']],
            ['key' => 'copywriting_tools', 'name' => '智能文案功能', 'terminal' => ['mobile', 'pc'], 'params' => ['limit', 'category_code', 'tool_codes']],
            ['key' => 'ai_tools', 'name' => 'AI工具入口', 'terminal' => ['mobile', 'pc'], 'params' => ['limit']],
            ['key' => 'image_cases', 'name' => '图片案例', 'terminal' => ['mobile', 'pc'], 'params' => ['limit']],
            ['key' => 'video_cases', 'name' => '视频案例', 'terminal' => ['mobile', 'pc'], 'params' => ['limit']],
            ['key' => 'home_remixes', 'name' => '首页灵感模板', 'terminal' => ['mobile'], 'params' => ['limit']],
            ['key' => 'digital_human_cases', 'name' => '数字人案例', 'terminal' => ['mobile', 'pc'], 'params' => ['limit']],
            ['key' => 'app_entries', 'name' => '应用入口', 'terminal' => ['mobile', 'pc'], 'params' => ['terminal']],
            ['key' => 'assets', 'name' => '资产/作品', 'terminal' => ['mobile', 'pc'], 'params' => ['limit']],
            ['key' => 'recent_tasks', 'name' => '最近创作', 'terminal' => ['mobile'], 'params' => ['limit']],
            ['key' => 'user_profile', 'name' => '用户资料', 'terminal' => ['mobile'], 'params' => []],
            ['key' => 'membership_summary', 'name' => '会员摘要', 'terminal' => ['mobile'], 'params' => []],
            ['key' => 'account_summary', 'name' => '账户额度', 'terminal' => ['mobile'], 'params' => []],
            ['key' => 'user_assets', 'name' => '用户资产', 'terminal' => ['mobile'], 'params' => ['limit']],
            ['key' => 'user_works', 'name' => '已完成作品', 'terminal' => ['mobile'], 'params' => ['limit']],
        ];
    }

    public static function applyToPage(array $page, array $context = []): array
    {
        $meta = self::decodeJson((string)($page['meta'] ?? ''), []);
        $pageVisibility = (array)($page['visibility'] ?? $meta[0]['content']['visibility'] ?? []);
        if (!self::passesVisibility($pageVisibility, $context)) {
            $page['data'] = '[]';
            $page['resolved_sources'] = [];
            return $page;
        }

        $data = self::decodeJson((string)($page['data'] ?? '[]'), []);
        $filtered = [];
        $refs = [];
        foreach ($data as $widget) {
            if (!is_array($widget)) {
                continue;
            }
            // Historical published snapshots may contain only `{name, title,
            // content:{}}`. The editor fills defaults client-side, but public
            // H5/mini-program requests must resolve the same standard source
            // before collecting refs; otherwise widgets such as news render
            // as empty in the published app.
            $widget = self::normalizeWidgetRuntime($widget);
            if (!self::passesVisibility((array)($widget['visibility'] ?? $widget['content']['visibility'] ?? []), $context)) {
                continue;
            }
            $filteredWidget = self::filterWidget($widget, $context);
            $filtered[] = $filteredWidget;
            self::collectWidgetRefs($filteredWidget, $refs, $context);
        }

        $page['data'] = self::encodeJson($filtered);
        $page['resolved_sources'] = self::resolveRefs((int)($context['tenant_id'] ?? 0), array_values($refs), $context);
        $urls=\app\common\service\decorate\agent\DecorationAgentAssetReferences::resolveUrls(['data'=>$filtered,'meta'=>$meta],(int)($context['tenant_id']??0));
        if($urls){$page['resolved_asset_urls']=$urls;$page['resolved_sources']['__decoration_asset_urls']=$urls;}
        if (($page['page_code'] ?? '') === 'user' && ($page['terminal'] ?? '') === 'mobile') {
            $page['resolved_sources']['__features'] = [
                'distribution_enabled' => DistributionService::isEnabled((int)($context['tenant_id'] ?? 0)) ? 1 : 0,
            ];
        }
        return $page;
    }

    public static function passesVisibility(array $visibility, array $context): bool
    {
        $rules = (array)($visibility['rules'] ?? []);
        if (!$rules) {
            return true;
        }
        $mode = (string)($visibility['mode'] ?? 'all');
        $results = array_map(fn($rule) => self::matchRule((array)$rule, $context), $rules);
        return $mode === 'any' ? in_array(true, $results, true) : !in_array(false, $results, true);
    }

    public static function resolve(string $key, array $params, int $tenantId, array $context = []): array
    {
        $limit = max(1, min(50, (int)($params['limit'] ?? 12)));
        return match ($key) {
            'article' => self::articles($tenantId, $limit, (string)($params['sort'] ?? 'new')),
            'image_cases' => self::cases($tenantId, ['aigc_image'], ['limit' => $limit, 'media_type' => 'image']),
            'video_cases' => self::cases($tenantId, ['aigc_video'], ['limit' => $limit, 'media_type' => 'video']),
            'home_remixes' => self::homeRemixSource($tenantId, $limit)['items'],
            'digital_human_cases' => self::cases($tenantId, ['aigc_digital_human', 'image_human'], ['limit' => $limit]),
            'app_entries' => self::appEntries($tenantId, (string)($params['terminal'] ?? $context['terminal'] ?? 'pc')),
            'copywriting_tools' => self::copywritingTools($tenantId, $limit, $params, $context),
            'ai_tools' => self::aiTools($tenantId, $limit),
            'assets' => [],
            'recent_tasks' => self::recentTasks($tenantId, (int)($context['user_id'] ?? 0), $limit),
            'user_profile' => self::userProfile($tenantId, (int)($context['user_id'] ?? 0)),
            'membership_summary' => self::membershipSummary($tenantId, (int)($context['user_id'] ?? 0)),
            'account_summary' => self::accountSummary($tenantId, (int)($context['user_id'] ?? 0)),
            'user_assets' => self::userAssets($tenantId, (int)($context['user_id'] ?? 0), $limit),
            'user_works' => DecorateWorkSourceService::lists($tenantId, (int)($context['user_id'] ?? 0), $limit),
            default => [],
        };
    }

    public static function homeRemixSource(int $tenantId, int $limit): array
    {
        $page = CaseRemixTemplates::mobileCards($tenantId, ['limit' => $limit]);
        return ['items' => $page['lists'], 'count' => $page['count'], 'categories' => $page['categories']];
    }

    private static function appEntries(int $tenantId, string $terminal): array
    {
        // The decoration terminal is mobile; application manifests register UniApp entries.
        $terminal = $terminal === 'mobile' ? 'uniapp' : $terminal;
        $entries = AppFrontendManifestService::tenantEntries($tenantId, $terminal);
        if ($terminal === 'pc') {
            return array_values(array_filter($entries, static fn(array $row): bool => TenantToolCatalogue::isStandalone($row['app_code'])));
        }
        if ($terminal !== 'uniapp' || !$entries) {
            return $entries;
        }

        $appCodes = array_values(array_unique(array_column($entries, 'app_code')));
        $displayConfigs = AppDisplayConfigService::map($tenantId, $appCodes);
        foreach ($entries as &$entry) {
            $cover = trim((string)($displayConfigs[$entry['app_code']]['cover_url'] ?? ''));
            if ($cover !== '') {
                $entry['cover_url'] = $cover;
            }
        }
        unset($entry);
        return $entries;
    }

    private static function appEntryCategories(int $tenantId, array $entries): array
    {
        $appCodes = array_values(array_unique(array_column($entries, 'app_code')));
        if (!$appCodes) {
            return [];
        }
        $catalogue = TenantToolCatalogue::forAvailableApps($tenantId, $appCodes);
        $categories = array_values(array_filter($catalogue['categories'], static fn(array $category): bool => $category['app_codes'] !== []));
        $assigned = array_merge(...array_column($categories, 'app_codes'));
        $uncategorized = array_values(array_diff($appCodes, $assigned));
        if ($uncategorized) {
            $categories[] = ['id' => 'uncategorized', 'label' => '未分类', 'app_codes' => $uncategorized];
        }
        return $categories;
    }

    private static function resolveRefs(int $tenantId, array $refs, array $context): array
    {
        $resolved = [];
        foreach ($refs as $ref) {
            $key = (string)($ref['key'] ?? '');
            if ($key === '') {
                continue;
            }
            $params = (array)($ref['params'] ?? []);
            $source = $key === 'home_remixes'
                ? self::homeRemixSource($tenantId, (int)($params['limit'] ?? 12))
                : ['items' => self::resolve($key, $params, $tenantId, $context)];
            if ($key === 'app_entries' && in_array($params['terminal'] ?? $context['terminal'] ?? 'pc', ['mobile', 'uniapp'], true)) {
                $source['categories'] = self::appEntryCategories($tenantId, $source['items']);
            }
            $row = ['key' => $key, 'params' => $params] + $source;
            $resolved[self::sourceCacheKey($ref)] = $row;
            // Keep the legacy key alias for existing clients, but do not let a
            // later widget with different params silently replace the first row.
            if (!array_key_exists($key, $resolved)) {
                $resolved[$key] = $row;
            }
        }
        return $resolved;
    }

    private static function widgetSourceRef(array $widget): array
    {
        $content = (array)($widget['content'] ?? []);
        $source = (array)($content['source'] ?? []);
        $key = (string)(array_key_exists('source_key', $content) ? $content['source_key'] : ($source['key'] ?? ''));
        if ($key === '') {
            return [];
        }
        return [
            'key' => $key,
            'params' => (array)(array_key_exists('source_params', $content) ? $content['source_params'] : (array_key_exists('source_key', $content) ? [] : ($source['params'] ?? []))),
        ];
    }

    private static function collectWidgetRefs(array $widget, array &$refs, array $context): void
    {
        $ref = self::widgetSourceRef($widget);
        if ($ref) {
            $refs[self::sourceCacheKey($ref)] = $ref;
        }
        foreach ((array)($widget['children'] ?? []) as $child) {
            if (is_array($child) && self::passesVisibility((array)($child['visibility'] ?? $child['content']['visibility'] ?? []), $context)) {
                self::collectWidgetRefs($child, $refs, $context);
            }
        }
    }

    private static function filterWidget(array $widget, array $context): array
    {
        $widget = self::normalizeWidgetRuntime($widget);
        if (($widget['name'] ?? '') === 'commerce-entries') {
            $tenantId = (int)($context['tenant_id'] ?? 0);
            $enabled = $tenantId > 0 && DistributionService::isEnabled($tenantId);
            $widget['content']['data'] = array_values(array_filter(
                (array)($widget['content']['data'] ?? []),
                static fn($row): bool => is_array($row) && ($enabled || (
                    ($row['key'] ?? '') !== 'distribution'
                    && !in_array((string)($row['link']['path'] ?? ''), ['/pages/distribution/distribution', '/pages/distribution/withdrawal'], true)
                ))
            ));
        }
        if (!isset($widget['children']) || !is_array($widget['children'])) {
            return $widget;
        }
        $children = [];
        foreach ($widget['children'] as $child) {
            if (!is_array($child) || !self::passesVisibility((array)($child['visibility'] ?? $child['content']['visibility'] ?? []), $context)) {
                continue;
            }
            $children[] = self::filterWidget($child, $context);
        }
        $widget['children'] = $children;
        return $widget;
    }

    /**
     * Fill only the non-destructive runtime defaults needed for data-source
     * resolution. Draft/published JSON remains unchanged in storage.
     */
    private static function normalizeWidgetRuntime(array $widget): array
    {
        $name = (string)($widget['name'] ?? '');
        $content = (array)($widget['content'] ?? []);
        $sourceDefaults = [
            'news' => 'article',
            'case-feed' => 'image_cases',
            'app-collection' => 'app_entries',
            'cw-tool-collection' => 'copywriting_tools',
            'creation-entry-grid' => 'ai_tools',
            'recent-tasks' => 'recent_tasks',
            'user-hero' => 'user_profile',
            'user-stats' => 'user_profile',
            'membership-card' => 'membership_summary',
            'account-quota' => 'account_summary',
            'asset-entries' => 'user_assets',
        ];
        // Promote a saved legacy binding before applying defaults. A canonical
        // empty key is an explicit clear and must not fetch a stale/default source.
        if (!array_key_exists('source_key', $content) && !empty($content['source']['key'])) {
            $content['source_key'] = (string)$content['source']['key'];
            if (!array_key_exists('source_params', $content)) {
                $content['source_params'] = (array)($content['source']['params'] ?? []);
            }
        }
        if (!array_key_exists('source_key', $content) && isset($sourceDefaults[$name])) {
            $content['source_key'] = $sourceDefaults[$name];
            if (!array_key_exists('data_mode', $content)) {
                $content['data_mode'] = 'hybrid';
            }
            if (!isset($content['source_params']) || !is_array($content['source_params'])) {
                $content['source_params'] = [];
            }
        }
        if (!array_key_exists('enabled', $content)) {
            $content['enabled'] = 1;
        }
        $widget['content'] = $content;
        return $widget;
    }

    private static function sourceCacheKey(array $ref): string
    {
        return md5(json_encode($ref, JSON_UNESCAPED_UNICODE));
    }

    private static function matchRule(array $rule, array $context): bool
    {
        $field = (string)($rule['field'] ?? '');
        $operator = (string)($rule['operator'] ?? 'eq');
        $expected = $rule['value'] ?? null;
        $actual = self::contextValue($field, $context);

        if ($field === 'time_range') {
            $now = time();
            $start = strtotime((string)($rule['start'] ?? '')) ?: 0;
            $end = strtotime((string)($rule['end'] ?? '')) ?: 0;
            return (!$start || $now >= $start) && (!$end || $now <= $end);
        }
        if ($field === 'user_bucket') {
            $bucket = (int)($context['user_bucket'] ?? 0);
            return $bucket >= (int)($rule['min'] ?? 0) && $bucket <= (int)($rule['max'] ?? 99);
        }

        return match ($operator) {
            'neq' => (string)$actual !== (string)$expected,
            'in' => in_array((string)$actual, array_map('strval', (array)$expected), true),
            'contains' => str_contains((string)$actual, (string)$expected),
            default => (string)$actual === (string)$expected,
        };
    }

    private static function contextValue(string $field, array $context)
    {
        if (str_starts_with($field, 'query.')) {
            $name = substr($field, 6);
            return $context['query'][$name] ?? '';
        }
        return $context[$field] ?? '';
    }

    private static function articles(int $tenantId, int $limit, string $sort): array
    {
        $orderRaw = $sort === 'hot' ? 'click_actual + click_virtual desc, id desc' : 'id desc';
        $query = Article::withoutGlobalScope()
            ->field('id,title,desc,abstract,image,author,click_virtual,click_actual,create_time')
            ->where(['is_show' => 1, 'tenant_id' => $tenantId])
            ->orderRaw($orderRaw)
            ->limit($limit);
        $articles = $query->append(['click'])->hidden(['click_virtual', 'click_actual'])->select()->toArray();

        if ($articles === [] && $tenantId > 0) {
            $articles = Article::withoutGlobalScope()
                ->field('id,title,desc,abstract,image,author,click_virtual,click_actual,create_time')
                ->where(['is_show' => 1, 'tenant_id' => 0])
                ->orderRaw($orderRaw)
                ->limit($limit)
                ->append(['click'])
                ->hidden(['click_virtual', 'click_actual'])
                ->select()
                ->toArray();
        }

        return $articles;
    }

    private static function cases(int $tenantId, array $appCodes, array $params): array
    {
        try {
            return CaseGalleryService::listsByAppCodes($tenantId, $appCodes, $params, true);
        } catch (\Throwable $e) {
            return [];
        }
    }

    private static function copywritingTools(int $tenantId, int $limit, array $params, array $context): array
    {
        if ($tenantId <= 0) return [];
        \app\common\service\app\aigc_copywriting\CopywritingBootstrap::ensureTenant($tenantId);
        $pc = ($context['terminal'] ?? 'mobile') === 'pc';
        $terminal = $pc ? 'pc' : (($context['channel'] ?? 'h5') === 'mp_weixin' ? 'mp-weixin' : 'h5');
        $categories = \app\common\service\app\aigc_copywriting\CopywritingCategoryService::lists($tenantId);
        $visible = [];
        foreach ($categories as $category) {
            if ($category['is_visible'] && (empty($params['category_code']) || $category['code'] === $params['category_code'])) {
                $visible[] = (int)$category['id'];
            }
        }
        $codes = $params['tool_codes'] ?? [];
        if (is_string($codes)) $codes = array_filter(array_map('trim', explode(',', $codes)));
        $rows = \app\common\service\app\aigc_copywriting\CopywritingToolService::lists($tenantId, true, $terminal);
        $items = [];
        foreach ($rows as $row) {
            if (!in_array((int)$row['category_id'], $visible, true) || ($codes && !in_array($row['tool_code'], $codes, true))) continue;
            $path = $pc ? '/app/aigc_copywriting/tool/'.rawurlencode($row['tool_code']) : '/apps/aigc_copywriting/pages/tool/index';
            $items[] = ['id'=>$row['tool_code'], 'title'=>$row['name'], 'description'=>$row['description'], 'sub_title'=>$row['description'], 'image'=>$row['icon'], 'app_code'=>'aigc_copywriting', 'category'=>$row['category_id'], 'link'=>['path'=>$path, 'query'=>['code'=>$row['tool_code'], 'tenant_id'=>$tenantId]]];
            if (count($items) >= $limit) break;
        }
        return $items;
    }

    private static function aiTools(int $tenantId, int $limit = 12): array
    {
        $cards = [];
        $paths = self::aiToolPaths($tenantId);
        foreach (AppDisplayConfigService::lists($tenantId) as $display) {
            if ((int)($display['status'] ?? 1) !== 1 || (int)($display['is_recommend'] ?? 0) !== 1) {
                continue;
            }
            $appCode = (string)($display['app_code'] ?? '');
            if ($appCode === '' || !TenantToolCatalogue::isStandalone($appCode) || ($paths !== [] && !isset($paths[$appCode]))) {
                continue;
            }
            $cards[] = [
                'id' => $appCode,
                'app_code' => $appCode,
                'path' => self::aiToolPath($appCode, $paths[$appCode] ?? ''),
                'title' => $display['title'] ?? $appCode,
                'description' => $display['description'] ?? '',
                'cover' => $display['cover_url'] ?: '',
                'cover_preview_type' => $display['cover_preview_type'],
                'cover_preview_url' => $display['cover_preview_url'],
                'virtual_use_count' => $display['virtual_use_count'] ?? '',
                'sort' => (int)($display['sort'] ?? 0),
                'is_recommend' => 1,
            ];
        }
        return array_slice($cards, 0, max(1, min(50, $limit)));
    }

    private static function userProfile(int $tenantId, int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }
        $user = User::field('id,nickname,avatar,user_money,mobile')->where(['id' => $userId, 'tenant_id' => $tenantId])->findOrEmpty();
        if ($user->isEmpty()) {
            return [];
        }
        $row = $user->toArray();
        return [[
            'id' => (int)$row['id'],
            'title' => (string)($row['nickname'] ?: '用户'),
            'name' => (string)($row['nickname'] ?: '用户'),
            'image' => (string)($row['avatar'] ?? ''),
            'quota' => (string)($row['user_money'] ?? '0'),
            'masked_mobile' => empty($row['mobile']) ? '' : preg_replace('/^(\d{3})\d+(\d{4})$/', '$1****$2', (string)$row['mobile']),
            'avatar_count' => self::personalAssetCount(AigcDigitalHumanAvatar::class, $tenantId, $userId),
            'voice_count' => self::personalAssetCount(AigcDigitalHumanVoice::class, $tenantId, $userId),
        ]];
    }

    private static function personalAssetCount(string $model, int $tenantId, int $userId): ?int
    {
        try {
            return $model::where(['tenant_id' => $tenantId, 'user_id' => $userId, 'source' => 'mine', 'delete_time' => 0])->count();
        } catch (\Throwable $e) {
            // An uninstalled app has no personal asset table; never present a
            // guessed zero as an actual business count.
            return null;
        }
    }

    private static function membershipSummary(int $tenantId, int $userId): array
    {
        if ($userId <= 0) {
            return [];
        }
        $membership = MembershipService::status($tenantId, $userId);
        return [[
            'title' => (string)($membership['membership_plan'] ?: '普通用户'),
            'sub_title' => (string)($membership['member_status_text'] ?? ''),
            'tag' => (int)($membership['is_member'] ?? 0) === 1 ? '会员' : '',
            'expire_time' => (int)($membership['member_expire_time'] ?? 0) >= 4294967295
                ? '永久有效' : (string)($membership['member_expire_time_text'] ?? ''),
            'action_text' => (int)($membership['member_expire_time'] ?? 0) >= 4294967295
                ? '查看套餐'
                : (($membership['member_status'] ?? '') === MembershipService::MEMBER_ACTIVE ? '立即续费' : '立即开通'),
        ]];
    }

    private static function accountSummary(int $tenantId, int $userId): array
    {
        $profile = self::userProfile($tenantId, $userId);
        if (!$profile) {
            return [];
        }
        return [[
            'title' => '可用点数',
            'sub_title' => (string)($profile[0]['quota'] ?? '0'),
            'tag' => '点数',
        ]];
    }

    private static function recentTasks(int $tenantId, int $userId, int $limit): array
    {
        if ($userId <= 0) {
            return [];
        }
        try {
            return AiAppTask::field('id,app_code,action_code,status,progress,create_time')
                ->where(['tenant_id' => $tenantId, 'user_id' => $userId])
                ->order('id', 'desc')->limit($limit)->select()->toArray();
        } catch (\Throwable $e) {
            return [];
        }
    }

    private static function userAssets(int $tenantId, int $userId, int $limit): array
    {
        return array_map(static function (array $task): array {
            return [
                'id' => (int)($task['id'] ?? 0),
                'title' => (string)($task['app_code'] ?: 'AI作品'),
                'sub_title' => (string)($task['status'] ?? ''),
                'tag' => (string)($task['action_code'] ?? ''),
            ];
        }, self::recentTasks($tenantId, $userId, $limit));
    }

    private static function aiToolPaths(int $tenantId): array
    {
        try {
            $entries = AppFrontendManifestService::tenantEntries($tenantId, 'pc');
        } catch (\Throwable $e) {
            return [];
        }

        $paths = [];
        foreach ($entries as $entry) {
            $appCode = trim((string)($entry['app_code'] ?? ''));
            $path = trim((string)($entry['path'] ?? ''));
            if ($appCode !== '' && $path !== '' && !isset($paths[$appCode])) {
                $paths[$appCode] = $path;
            }
        }
        return $paths;
    }

    private static function aiToolPath(string $appCode, string $manifestPath = ''): string
    {
        return match ($appCode) {
            'aigc_image' => '/ai/create?type=image',
            'aigc_video' => '/ai/create?type=video',
            'aigc_digital_human' => '/ai/avatar',
            'image_human' => '/ai/avatar?tab=image_human',
            'smart_clip' => '/ai/smart_clip',
            'aigc_canvas' => '/app/aigc_canvas',
            'aigc_llm' => '/app/aigc_llm',
            'aigc_short_drama' => '/ai/short-drama',
            default => $manifestPath !== '' ? $manifestPath : '/ai/tools/' . $appCode,
        };
    }

    private static function decodeJson(string $value, array $default): array
    {
        $data = json_decode($value, true);
        return is_array($data) ? $data : $default;
    }

    private static function encodeJson(array $value): string
    {
        return json_encode($value, JSON_UNESCAPED_UNICODE);
    }
}
