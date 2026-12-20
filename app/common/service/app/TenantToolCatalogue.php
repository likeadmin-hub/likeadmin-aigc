<?php
declare(strict_types=1);

namespace app\common\service\app;

use app\common\model\TenantConfig;
use app\common\model\app\App;
use app\common\model\tenant\Tenant;
use InvalidArgumentException;
use think\facade\Db;

final class TenantToolCatalogue
{
    // Keep Agent capabilities in the application registry and access checks.
    // Only standalone tools have a destination in PC catalogues and decoration.
    public static function isStandalone(string $code): bool
    {
        return !in_array($code, ['aigc_ppt','aigc_word'], true);
    }

    private const DEFAULT_GROUPS = [
        'image' => ['图像创作', ['aigc_image', 'aigc_depth_replication']],
        'image_editing' => ['图片编辑', ['aigc_layer_decomposition', 'aigc_local_redraw', 'aigc_outpaint', 'aigc_background_removal',
            'aigc_style_transfer', 'aigc_photo_restore', 'aigc_image_translate', 'aigc_one_click_cleanup']],
        'video' => ['视频创作', ['aigc_video', 'smart_clip', 'aigc_motion', 'aigc_action_transfer', 'aigc_motion_sync', 'aigc_animate_replace',
            'aigc_person_replacement', 'aigc_video_replication', 'aigc_watermark_removal', 'aigc_video_enhance']],
        'audio' => ['音频创作', ['aigc_music', 'aigc_music_cover']],
        'avatar' => ['数字人', ['aigc_digital_human', 'aigc_pic_lipsync', 'image_human']],
        'commerce' => ['电商商务', ['aigc_product_image', 'aigc_poster_remake', 'aigc_product_detail', 'aigc_product_suite', 'aigc_product_multi_angle',
            'aigc_fashion_lookbook', 'aigc_model_wear', 'aigc_fitting', 'aigc_product_promo_video', 'aigc_product_video',
            'aigc_sale_video', 'aigc_story_commerce', 'aigc_store_visit', 'aigc_geo']],
        'portrait' => ['人像摄影', ['aigc_hairstyle', 'aigc_makeup_restyle']],
        'text' => ['文案创作', ['aigc_copywriting', 'aigc_llm']],
        'studio' => ['工作室', ['aigc_canvas', 'aigc_short_drama']],
    ];
    private const DEFAULT_RECOMMENDED = ['aigc_image', 'aigc_video', 'aigc_product_suite', 'aigc_product_detail', 'aigc_canvas', 'smart_clip'];
    private const RESERVED_NAMES = ['全部', '推荐', '收藏', '未分类', 'all', 'recommended', 'favorites', 'uncategorized'];
    private const MAX_CATEGORIES = 30;
    private const MAX_TOOLS = 250;

    public static function forAdmin(int $tenantId): array
    {
        $codes = self::marketAppCodes();
        return self::forAvailableApps($tenantId, $codes) + ['app_codes' => $codes];
    }

    public static function forAvailableApps(int $tenantId, array $codes): array
    {
        $document = $tenantId > 0 ? self::readDocument($tenantId) : self::defaults();
        $available = array_fill_keys(array_filter($codes, [self::class, 'isStandalone']), true);
        $filter = static fn(array $items): array => array_values(array_filter($items, static fn(string $code): bool => isset($available[$code])));
        $assigned = [];
        $categoryIndexById = [];
        foreach ($document['categories'] as $idx => &$category) {
            $category['app_codes'] = $filter($category['app_codes']);
            $categoryIndexById[(string)($category['id'] ?? '')] = $idx;
            foreach ($category['app_codes'] as $code) {
                $assigned[$code] = true;
            }
        }
        unset($category);
        // Automatically attach newly installed/enabled standalone apps to their declared
        // manifest tool_category (or default group) when not yet placed by the tenant.
        foreach (array_keys($available) as $code) {
            if (isset($assigned[$code])) {
                continue;
            }
            $preferredGroup = self::inferCategoryId($code);
            if ($preferredGroup !== '' && isset($categoryIndexById[$preferredGroup])) {
                $document['categories'][$categoryIndexById[$preferredGroup]]['app_codes'][] = $code;
                $assigned[$code] = true;
            }
        }
        $document['recommended'] = $filter($document['recommended']);
        return $document;
    }

    private static function inferCategoryId(string $code): string
    {
        $meta = AppFrontendManifestService::pcManifestMeta($code);
        $declared = trim((string)($meta['tool_category'] ?? ''));
        if ($declared !== '') {
            return $declared;
        }
        foreach (self::DEFAULT_GROUPS as $groupId => [, $groupCodes]) {
            if (in_array($code, $groupCodes, true)) {
                return $groupId;
            }
        }
        return '';
    }

    public static function save(int $tenantId, array $payload): array
    {
        if ($tenantId <= 0) {
            throw new InvalidArgumentException('租户无效');
        }
        $codes = self::marketAppCodes();
        $data = self::validate($payload, $codes);
        $saved = Db::transaction(static function () use ($tenantId, $data): array {
            if (!Tenant::where('id', $tenantId)->field('id')->lock(true)->find()) {
                throw new InvalidArgumentException('租户不存在');
            }
            $current = self::readDocument($tenantId);
            if ($data['revision'] !== $current['revision']) {
                throw new InvalidArgumentException('分类配置已有更新，请重新打开后再保存');
            }
            $next = $data;
            $next['revision']++;
            $scope = self::scope($tenantId);
            $row = TenantConfig::where($scope)->findOrEmpty();
            $value = json_encode($next, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            if ($row->isEmpty()) {
                TenantConfig::create($scope + ['value' => $value]);
            } else {
                $row->save(['value' => $value]);
            }
            return $next;
        });
        return $saved + ['app_codes' => $codes];
    }

    private static function scope(int $tenantId): array
    {
        return ['tenant_id' => $tenantId, 'type' => 'app_center', 'name' => 'tool_catalogue'];
    }

    private static function readDocument(int $tenantId): array
    {
        $value = TenantConfig::where(self::scope($tenantId))->value('value');
        $data = is_string($value) ? json_decode($value, true) : null;
        return is_int($data['revision'] ?? null) && is_array($data['categories'] ?? null) && is_array($data['recommended'] ?? null)
            ? $data
            : self::defaults();
    }

    private static function defaults(): array
    {
        $categories = [];
        foreach (self::DEFAULT_GROUPS as $id => [$label, $codes]) {
            $categories[] = ['id' => $id, 'label' => $label, 'app_codes' => $codes];
        }
        return ['revision' => 0, 'categories' => $categories, 'recommended' => self::DEFAULT_RECOMMENDED];
    }

    private static function marketAppCodes(): array
    {
        $codes = App::whereIn('status', [AppRegistryService::STATUS_INSTALLED, AppRegistryService::STATUS_DISABLED])
            ->whereNotIn('code', RetiredAppService::CODES)->column('code');
        return array_values(array_filter(array_unique([...$codes, ...AppAccessService::DISPLAY_MANAGED_APP_CODES]), [self::class, 'isStandalone']));
    }

    private static function validate(array $payload, array $codes): array
    {
        $revision = $payload['revision'] ?? null;
        $categories = $payload['categories'] ?? null;
        if (!is_int($revision) || $revision < 0 || !is_array($categories) || !array_is_list($categories) || count($categories) > self::MAX_CATEGORIES) {
            throw new InvalidArgumentException('分类配置无效，最多可设置 30 个分类');
        }
        $known = array_fill_keys($codes, true);
        $ids = $names = $assigned = $rows = [];
        foreach ($categories as $category) {
            if (!is_array($category)) {
                throw new InvalidArgumentException('分类配置无效');
            }
            $id = $category['id'] ?? null;
            $label = is_string($category['label'] ?? null) ? trim($category['label']) : '';
            $nameKey = mb_strtolower($label);
            if (!is_string($id) || !preg_match('/\A[a-z][a-z0-9_]{0,39}\z/', $id) || isset($ids[$id]) || in_array($id, self::RESERVED_NAMES, true)
                || $label === '' || mb_strlen($label) > 24 || preg_match('/\p{C}/u', $label) !== 0
                || isset($names[$nameKey]) || in_array($nameKey, self::RESERVED_NAMES, true)) {
                throw new InvalidArgumentException('分类名称须为 1 至 24 字，不可重复或使用系统分类名称');
            }
            $ids[$id] = $names[$nameKey] = true;
            $appCodes = self::validateCodes($category['app_codes'] ?? null, $known);
            foreach ($appCodes as $code) {
                if (isset($assigned[$code])) {
                    throw new InvalidArgumentException('同一个工具只能归入一个分类');
                }
                $assigned[$code] = true;
            }
            $rows[] = ['id' => $id, 'label' => $label, 'app_codes' => $appCodes];
        }
        return ['revision' => $revision, 'categories' => $rows, 'recommended' => self::validateCodes($payload['recommended'] ?? null, $known)];
    }

    private static function validateCodes(mixed $codes, array $known): array
    {
        if (!is_array($codes) || !array_is_list($codes) || count($codes) > self::MAX_TOOLS) {
            throw new InvalidArgumentException('工具列表无效');
        }
        foreach ($codes as $code) {
            if (!is_string($code) || !isset($known[$code])) {
                throw new InvalidArgumentException('所选工具已不可用，请重新打开分类配置');
            }
        }
        return array_values(array_unique($codes));
    }
}
