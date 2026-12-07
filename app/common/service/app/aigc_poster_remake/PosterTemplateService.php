<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_poster_remake;

use app\common\service\app\TenantImageTemplateCatalog;
use app\common\service\FileService;
use InvalidArgumentException;

final class PosterTemplateService extends TenantImageTemplateCatalog
{
    protected const TYPE = 'aigc_poster_remake_template';
    private const PUBLIC_COVER_ORIGIN = 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com';
    private const COVERS = [
        'pop_print' => self::PUBLIC_COVER_ORIGIN.'/poster-templates/pop-print/v3-1322c7adadb1.webp',
        'studio_still_life' => self::PUBLIC_COVER_ORIGIN.'/uploads/builtin/inspiration-shared/e1afe33785e80d06979aa0999a8b9f1f12351837cef24ceb37c3eff2c03b1b0c.jpg',
        'pace_shift' => self::PUBLIC_COVER_ORIGIN.'/uploads/builtin/inspiration-shared/f24f1432c2945abeed2d195e72c73fa0ef3a43c58a04392d28480606df2e165d.jpg',
    ];

    public static function covers(int $tenant, array $rows): array
    {
        $ids = array_values(array_unique(array_filter(array_column($rows, 'cover_file_id'))));
        $files = $ids ? self::files($tenant)->whereIn('id', $ids)
            ->column('uri,storage_scope,storage_engine,storage_domain', 'id') : [];
        return array_map(static function (array $row) use ($tenant, $files): array {
            $id = (int)($row['cover_file_id'] ?? 0);
            $file = $files[$id] ?? null;
            $bundled = self::COVERS[$row['id']] ?? '';
            $url = $id
                ? ($file ? FileService::getFileUrlByStorage($file['uri'], (string)$file['storage_scope'], (string)$file['storage_engine'], (string)$file['storage_domain'], $tenant) : '')
                : $bundled;
            return $row + ['cover_url' => $url];
        }, $rows);
    }

    public static function snapshot(array $template): array
    {
        return array_intersect_key($template, array_flip(['id', 'version', 'name', 'ratio', 'quality', 'copy_enabled', 'cover_file_id']));
    }

    public static function save(int $tenant, array $params, array $defaults, array $outputOptions): string
    {
        $name = self::text($params, 'name', 60);
        $prompt = self::text($params, 'prompt', 4000);
        if ($name === '' || $prompt === '') throw new InvalidArgumentException('请填写模板名称和提示词');
        $ratio = self::text($params, 'ratio', 12);
        $quality = self::text($params, 'quality', 32);
        $status = self::integer($params, 'status', 0, 1);
        if (!preg_match('/^[1-9]\d?:[1-9]\d?$/D', $ratio) || $quality === ''
            || ($status === 1 && !in_array($quality, $outputOptions[$ratio] ?? [], true))) {
            throw new InvalidArgumentException('请选择可用的尺寸和分辨率');
        }
        $fileId = self::integer($params, 'cover_file_id', 0, PHP_INT_MAX);
        $fields = [
            'name' => $name, 'description' => self::text($params, 'description', 250), 'prompt' => $prompt,
            'ratio' => $ratio, 'quality' => $quality, 'cover_file_id' => $fileId, 'status' => $status,
            'copy_enabled' => (bool)self::integer($params, 'copy_enabled', 0, 1),
            'sort' => self::integer($params, 'sort', 0, 999999),
        ];
        $id = self::text($params, 'id', 60);
        return self::write($tenant, $id, $params, $defaults, static function () use ($tenant, $id, $fileId, $fields): array {
            if ((!$fileId && !isset(self::COVERS[$id])) || ($fileId && !self::files($tenant)->where('id', $fileId)->find())) {
                throw new InvalidArgumentException('请选择本租户素材库中的图片封面');
            }
            return $fields;
        });
    }

}
