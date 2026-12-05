<?php
declare(strict_types=1);

namespace app\common\service\case_gallery;

use InvalidArgumentException;
use think\facade\Db;

final class CaseRemixCategories
{
    private const TYPE = 'case_gallery_remix_category';
    public const MEDIA = ['image'=>'图片', 'video'=>'视频'];

    public static function assign(int $tenant, array &$templates): array
    {
        $stored = Db::name('tenant_config')->where(['tenant_id'=>$tenant, 'type'=>self::TYPE])
            ->order('id')->column('value', 'name');
        $registered = $stored;
        foreach ($templates as $row) {
            if (isset($row['category_id'])) $registered[$row['category_id']] ??= $row['category'];
        }
        $registeredByName = [];
        foreach (array_diff_key($registered, self::MEDIA) as $id => $name) {
            $registeredByName[mb_strtolower(trim($name))] ??= $id;
        }
        $names = self::MEDIA;
        foreach ($templates as &$row) {
            if (!isset($row['category_id']) && isset($row['preferred_existing_category'])) {
                $preferred = mb_strtolower(trim($row['preferred_existing_category']));
                if (isset($registeredByName[$preferred])) $row['category_id'] = $registeredByName[$preferred];
            }
            if (!isset($row['category_id'])) {
                $name = $row['category'];
                $legacyId = 'legacy_'.substr(hash('sha256', $name), 0, 32);
                // A registered legacy ID may have been renamed. Preserve that membership.
                $row['category_id'] = isset($registered[$legacyId]) ? $legacyId
                    : ($registeredByName[mb_strtolower(trim($name))] ?? $legacyId);
            }
            $id = $row['category_id'];
            $names[$id] ??= $registered[$id] ?? $row['category'];
        }
        return array_replace($names, $stored);
    }

    public static function save(int $tenant, array $input): string
    {
        $name = self::name($input['name'] ?? null);
        $id = $input['id'] ?? '';
        return Db::transaction(static function () use ($tenant, $name, $id, $input): string {
            // Template saves take the same tenant lock before selecting or creating a category.
            Db::name('tenant')->where('id', $tenant)->lock(true)->find();
            $names = self::tenantNames($tenant);
            if ($id !== '' && (!is_string($id) || !isset($names[$id]) || $names[$id] !== ($input['previous_name'] ?? null))) {
                throw new InvalidArgumentException('分类已更新，请刷新后重试');
            }
            foreach ($names as $key => $existing) {
                if ($key !== $id && mb_strtolower($existing) === mb_strtolower($name)) {
                    throw new InvalidArgumentException('分类名称已存在');
                }
            }
            return self::store($tenant, $id, $name);
        });
    }

    /** Called inside the template write transaction. Older editors can still submit a name alone. */
    public static function selectForTemplate(int $tenant, $id, string $name): array
    {
        $names = self::tenantNames($tenant);
        if ($id !== '') {
            if (!is_string($id) || !isset($names[$id]) || isset(self::MEDIA[$id])) throw new InvalidArgumentException('请选择本站的模板分类');
        } else {
            $name = self::name($name);
            foreach (array_diff_key($names, self::MEDIA) as $key => $existing) {
                if (mb_strtolower($existing) === mb_strtolower($name)) {
                    $id = $key;
                    break;
                }
            }
            if ($id === '' && in_array(mb_strtolower($name), array_map('mb_strtolower', array_intersect_key($names, self::MEDIA)), true)) {
                throw new InvalidArgumentException('分类名称已被图片或视频案例使用');
            }
        }
        $name = $names[$id] ?? $name;
        return ['category_id'=>self::store($tenant, $id, $name), 'category'=>$name];
    }

    private static function tenantNames(int $tenant): array
    {
        $templates = CaseRemixTemplates::catalog($tenant, CaseRemixTemplates::defaults());
        return self::assign($tenant, $templates);
    }

    private static function name($value): string
    {
        $name = is_string($value) ? trim($value) : '';
        if ($name === '' || mb_strlen($name) > 30) throw new InvalidArgumentException('请输入 1 至 30 字的分类名称');
        return $name;
    }

    private static function store(int $tenant, string $id, string $name): string
    {
        if ($id === '') $id = 'cat_'.bin2hex(random_bytes(12));
        $key = ['tenant_id'=>$tenant, 'type'=>self::TYPE, 'name'=>$id];
        $row = Db::name('tenant_config')->where($key)->find();
        if (!$row) {
            Db::name('tenant_config')->insert($key + ['value'=>$name, 'create_time'=>time(), 'update_time'=>time()]);
        } elseif ($row['value'] !== $name) {
            Db::name('tenant_config')->where($key)->update(['value'=>$name, 'update_time'=>time()]);
        }
        return $id;
    }
}
