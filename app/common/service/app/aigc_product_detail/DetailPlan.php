<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_product_detail;

/** The renderer receives only controlled layouts built from confirmed claims. */
final class DetailPlan
{
    public const OUTPUT = 'detail_1080_v1';
    public const TEMPLATE = 'clean_tech_v1';
    private const ROLES = ['hero', 'benefits', 'details', 'scene', 'specifications', 'brand_or_package'];

    public static function draft(array $params, array $assets): array
    {
        $language = $params['language'] ?? 'zh-CN';
        $sectionCount = $params['section_count'] ?? 6;
        if (!in_array($language, DetailSettings::LANGUAGES, true) || !is_int($sectionCount) || $sectionCount < 1 || $sectionCount > DetailSettings::MAX_SECTIONS
            || ($params['output_profile_code'] ?? self::OUTPUT) !== self::OUTPUT) {
            throw new DetailError('INPUT_INVALID', '请选择支持的语言、屏数和输出规格');
        }
        $facts = $params['facts'] ?? [];
        if (!is_array($facts) || !array_is_list($facts) || count($facts) < 1 || count($facts) > 20) {
            throw new DetailError('INPUT_INVALID', '请填写 1 至 20 条商品事实');
        }
        $confirmed = [];
        foreach ($facts as $index => $fact) {
            if (!is_array($fact)) {
                throw new DetailError('INPUT_INVALID', '商品事实格式无效');
            }
            $key = sprintf('f%02d', $index + 1);
            $confirmed[$key] = [
                'label' => self::text($fact['label'] ?? null, 24),
                'value' => self::text($fact['value'] ?? null, 72),
                'source' => 'user_input',
            ];
        }
        return [
            'product_name' => self::text($params['product_name'] ?? null, 80),
            'language' => $language,
            'section_count' => $sectionCount,
            'output_profile' => self::OUTPUT,
            'assets' => $assets,
            'facts' => $confirmed,
        ];
    }

    public static function plan(array $profile, mixed $sections): array
    {
        if (!is_array($sections) || !array_is_list($sections) || count($sections) !== $profile['section_count']) {
            throw new DetailError('PLAN_INVALID', '方案屏数必须和项目设置一致');
        }
        $plan = [];
        $titles = [];
        $assetSlots = ProjectAssets::orderedSlots($profile['assets']);
        foreach ($sections as $index => $section) {
            if (!is_array($section)) {
                throw new DetailError('PLAN_INVALID', '分屏格式无效');
            }
            $role = $section['role'] ?? '';
            $kind = $section['kind'] ?? '';
            if (!in_array($role, self::ROLES, true) || !in_array($kind, ['photo', 'cards', 'table'], true)
                || ($index === 0 && ($role !== 'hero' || $kind !== 'photo')) || ($index > 0 && $role === 'hero')
                || ($index > 0 && isset($profile['creation']) && !DetailMarket::rolesAllowed($profile['creation'], $role))) {
                throw new DetailError('PLAN_INVALID', '首屏需展示完整商品，其他屏请选择受支持的版式');
            }
            $title = self::text($section['title'] ?? null, 78);
            if (isset($titles[$title])) {
                throw new DetailError('PLAN_INVALID', '请调整重复的分屏标题');
            }
            $titles[$title] = true;
            $alternates = $section['title_options'] ?? [];
            if (!is_array($alternates) || !array_is_list($alternates) || count($alternates) > 3) {
                throw new DetailError('PLAN_INVALID', '每屏最多预先确认 3 条候选标题');
            }
            $options = array_values(array_unique([$title, ...array_map(fn($value) => self::text($value, 78), $alternates)]));
            $facts = self::factSelection($profile, $section['fact_ids'] ?? [], $kind === 'cards' ? 2 : 4);
            $entry = [
                'key' => sprintf('s%02d', $index + 1),
                'role' => $role, 'kind' => $kind,
                'label' => self::text($section['label'] ?? null, 28),
                'title' => $title, 'title_options' => $options, 'fact_ids' => $facts,
            ];
            if ($kind === 'photo') {
                $slot = $section['asset_slot'] ?? $assetSlots[$index % count($assetSlots)];
                if (!is_int($slot) || !isset($profile['assets'][$slot])) {
                    throw new DetailError('ASSET_FORBIDDEN', '分屏商品图不属于当前项目');
                }
                $entry['asset_slot'] = $slot;
                $entry['crop'] = self::crop($section['crop'] ?? [0, 0, 1000, 1000]);
                if ($index === 0 && $entry['crop'] !== [0, 0, 1000, 1000]) {
                    throw new DetailError('PLAN_INVALID', '首屏需保留完整商品原图');
                }
            }
            self::layout($profile, $entry);
            $plan[] = $entry;
        }
        return $plan;
    }

    public static function standard(array $profile): array
    {
        $roles = [
            ['hero', 'photo', '商品概览', 'Product overview'],
            ['benefits', 'cards', '核心卖点', 'Key benefits'],
            ['details', 'photo', '商品细节', 'Product details'],
            ['scene', 'cards', '使用场景', 'Use cases'],
            ['specifications', 'table', '规格参数', 'Specifications'],
            ['brand_or_package', 'cards', '商品信息', 'Product information'],
        ];
        $sections = [];
        $facts = array_keys($profile['facts']);
        $name = mb_substr($profile['product_name'], 0, 78);
        for ($index = 0; $index < $profile['section_count']; $index++) {
            $roleIndex = $index === 0 ? 0 : ($index - 1) % (count($roles) - 1) + 1;
            [$role, $kind, $chinese, $english] = $roles[$roleIndex];
            $label = $profile['language'] === 'en' ? $english : $chinese;
            $title = $index === 0 ? $name : $label;
            if ($index >= count($roles)) {
                $title .= ' ' . ($index + 1);
            }
            if ($index > 0 && $title === $name) {
                $title .= ' · ' . ($index + 1);
            }
            $sections[] = [
                'role' => $role, 'kind' => $kind, 'label' => $label, 'title' => $title,
                'fact_ids' => [$facts[$index % count($facts)]],
            ];
        }
        return self::plan($profile, $sections);
    }

    public static function edit(array $profile, array $approved, array $current, array $patch): array
    {
        if (!$patch || array_diff(array_keys($patch), ['title', 'fact_ids', 'crop'])) {
            throw new DetailError('INPUT_INVALID', '编辑仅支持已确认标题、文案顺序和商品裁切');
        }
        if (array_key_exists('title', $patch)) {
            if (!in_array($patch['title'], $approved['title_options'], true)) {
                throw new DetailError('FACTS_UNCONFIRMED', '请选择确认方案时已批准的标题');
            }
            $current['title'] = $patch['title'];
        }
        if (array_key_exists('fact_ids', $patch)) {
            $facts = self::factSelection($profile, $patch['fact_ids'], count($approved['fact_ids']));
            if (array_diff($facts, $approved['fact_ids'])) {
                throw new DetailError('FACTS_UNCONFIRMED', '编辑不能加入未确认的商品事实');
            }
            $current['fact_ids'] = $facts;
        }
        if (array_key_exists('crop', $patch)) {
            if ($approved['kind'] !== 'photo' || $approved['role'] === 'hero') {
                throw new DetailError('INPUT_INVALID', '仅商品细节照片可编辑裁切区域');
            }
            $current['crop'] = self::crop($patch['crop']);
        }
        self::layout($profile, $current);
        return $current;
    }

    public static function layout(array $profile, array $entry): array
    {
        $rows = array_map(static function (string $key) use ($profile): array {
            $fact = $profile['facts'][$key];
            return ['label' => $fact['label'], 'value' => $fact['value']];
        }, $entry['fact_ids']);
        $body = implode(str_starts_with($profile['language'], 'zh') ? '。' : ' · ', array_column($rows, 'value'));
        $section = [
            'key' => $entry['key'], 'kind' => $entry['kind'], 'label' => $entry['label'],
            'title' => $entry['title'], 'body' => self::text($body, 120),
        ];
        if ($entry['kind'] === 'photo') {
            $section['photo'] = ['file' => ProjectAssets::filename($entry['asset_slot']), 'crop' => $entry['crop']];
        } else {
            $section['rows'] = $rows;
        }
        return $section;
    }

    private static function factSelection(array $profile, mixed $facts, int $max): array
    {
        if (!is_array($facts) || !array_is_list($facts) || count($facts) < 1 || count($facts) > $max) {
            throw new DetailError('FACTS_UNCONFIRMED', '请选择适合当前版式的商品事实');
        }
        $seen = [];
        foreach ($facts as $id) {
            if (!is_string($id) || !isset($profile['facts'][$id]) || isset($seen[$id])) {
                throw new DetailError('FACTS_UNCONFIRMED', '商品事实无效或重复');
            }
            $seen[$id] = true;
        }
        return $facts;
    }

    private static function crop(mixed $crop): array
    {
        if (!is_array($crop) || !array_is_list($crop) || count($crop) !== 4
            || count(array_filter($crop, 'is_int')) !== 4
            || $crop[0] < 0 || $crop[1] < 0 || $crop[2] > 1000 || $crop[3] > 1000
            || $crop[2] - $crop[0] < 100 || $crop[3] - $crop[1] < 100) {
            throw new DetailError('INPUT_INVALID', '裁切范围无效');
        }
        return $crop;
    }

    public static function encode(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public static function decode(string $data): array
    {
        return json_decode($data, true, 32, JSON_THROW_ON_ERROR);
    }

    public static function text(mixed $value, int $limit): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen(trim($value)) > $limit
            || trim($value) === '' || preg_match('/\p{C}/u', $value)) {
            throw new DetailError('INPUT_INVALID', "文字无效或超过 {$limit} 字");
        }
        return trim($value);
    }
}
