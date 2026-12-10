<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

use InvalidArgumentException;
use think\facade\Db;

final class PptWorkflow
{
    public const TABLE = 'aigc_ppt_workflow';
    public const FRAMES = ['classic', 'band', 'rail'];
    public const TEMPLATES = [
        'report' => ['name' => '商务汇报', 'frame' => 'classic', 'theme' => 'business', 'layouts' => ['list','compare','table','chart','timeline']],
        'story' => ['name' => '叙事提案', 'frame' => 'rail', 'theme' => 'minimal', 'layouts' => ['list','timeline','compare']],
        'insight' => ['name' => '数据简报', 'frame' => 'band', 'theme' => 'technology', 'layouts' => ['chart','table','compare','list']],
    ];
    public static function options(array $input, array $allowed): array
    {
        $flow = $input['workflow'] ?? 'standard';
        if (!in_array($flow, $allowed, true)) throw new InvalidArgumentException('当前创作模式未开放');
        return [
            'workflow' => $flow, 'language' => PptDeck::text($input['language'] ?? '', 40),
            'tone' => PptDeck::text($input['tone'] ?? '', 45), 'verbosity' => PptDeck::text($input['verbosity'] ?? '', 30),
            'instructions' => PptDeck::text($input['instructions'] ?? '', 1500),
            'include_title' => (bool)($input['include_title'] ?? true), 'include_toc' => (bool)($input['include_toc'] ?? false),
            'auto_pages' => (bool)($input['auto_pages'] ?? false),
        ];
    }

    public static function get(int $id): array
    {
        return json_decode((string)Db::name(self::TABLE)->where('project_id', $id)->value('options'), true) ?: ['workflow' => 'standard'];
    }

    public static function put(int $id, array $options): void
    {
        Db::name(self::TABLE)->replace()->insert(['project_id' => $id, 'options' => json_encode($options, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
    }

    public static function template(mixed $value): array
    {
        if (is_string($value) && isset(self::TEMPLATES[$value])) return self::TEMPLATES[$value];
        if (!is_array($value)) throw new InvalidArgumentException('请选择有效的演示模板');
        $layouts = array_values(array_intersect(PptDeck::LAYOUTS, (array)($value['layouts'] ?? [])));
        if (!$layouts || !in_array($value['frame'] ?? '', self::FRAMES,true) || !isset(PptDeck::THEMES[$value['theme'] ?? ''])) throw new InvalidArgumentException('模板版式无效');
        $template = ['name' => PptDeck::text($value['name'] ?? '',80,true), 'theme' => $value['theme'], 'frame' => $value['frame'], 'layouts' => $layouts];
        $palette = [];
        foreach (PptDeck::THEMES['business'] as $key => $_) {
            $color = $value['palette'][$key] ?? '';
            if (is_string($color) && preg_match('/^[0-9A-F]{6}$/iD',$color)) $palette[$key] = strtoupper($color);
        }
        if (!empty($value['sequence']) && is_array($value['sequence'])) {
            $template['sequence'] = array_slice(array_values(array_filter($value['sequence'],static fn($layout) => in_array($layout,$layouts,true))),0,PptDeck::MAX_PAGES);
        }
        if (count($palette) === 4) $template['palette'] = $palette;
        return $template;
    }

    public static function brief(array $options): string
    {
        return '语言、口吻、详略、写作要求和结构选项：'.json_encode(array_intersect_key($options,array_flip(['language','tone','verbosity','instructions','include_title','include_toc'])),JSON_UNESCAPED_UNICODE)
            ."。include_title 为 false 时第一页直接进入正文，include_toc 为 true 时预留目录页。";
    }
}
