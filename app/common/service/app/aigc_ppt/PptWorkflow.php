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
    // Legacy design projects return to the standard template picker.
    public static function displayMode(string $stage, mixed $workflow): string
    {
        return $stage !== 'design' && $workflow === 'smart' ? 'smart' : 'standard';
    }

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

    public static function canRegenerate(array $project, array $options): bool
    {
        if ($project['stage'] !== 'render' || $project['status'] !== 'success'
            || !array_key_exists('creation_intent',$options)
            || (trim((string)$project['source']) === '' && empty($options['community_reference']))) return false;
        if (($options['workflow'] ?? '') === 'smart') return ($options['page_format'] ?? '') === PptSmartHtml::FORMAT;
        return ($options['page_format'] ?? '') === PptCatalogSlide::FORMAT
            && (isset($options['template']['catalog_key']) || isset($options['template']['native_pack']));
    }

    /** Reuse the reviewed outline (already includes the TOC), never the old execution or billing state. */
    public static function generationSnapshot(array $previous, array $allowed): array
    {
        $settings = self::options($previous,$allowed);
        $settings['auto_pages'] = false;
        $fields = $settings['workflow'] === 'smart'
            ? ['community_reference','smart_generation']
            : ['template','generated_outline','toc_count'];
        return $settings + array_intersect_key($previous,array_flip([...$fields,'original_prompt','creation_intent','page_format']));
    }

    public static function validateSubmission(array $options, int $pages, bool $hasDocuments): void
    {
        if ($hasDocuments && in_array(strtolower(trim($options['language'] ?? '')), ['', 'auto', 'auto (english)', 'auto-detect'], true)) {
            throw new InvalidArgumentException('使用参考文档时请选择输出语言');
        }
        if (!empty($options['include_toc']) && $pages < 3) {
            throw new InvalidArgumentException('包含目录时至少需要三页');
        }
    }

    public static function get(int $id): array
    {
        return json_decode((string)Db::name(self::TABLE)->where('project_id', $id)->value('options'), true) ?: ['workflow' => 'standard'];
    }

    public static function put(int $id, array $options): void
    {
        Db::name(self::TABLE)->replace()->insert(['project_id' => $id, 'options' => json_encode($options, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
    }

    /** Smart image callbacks share the workflow row with the text stream checkpoint. */
    public static function updateOptions(int $id, array $options): void
    {
        Db::name(self::TABLE)->where('project_id', $id)->update([
            'options' => json_encode($options, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ]);
    }

    public static function template(mixed $value): array
    {
        if (is_string($value) && isset(self::TEMPLATES[$value])) return self::TEMPLATES[$value];
        if (!is_array($value)) throw new InvalidArgumentException('请选择有效的演示模板');
        if (array_key_exists('catalog_key', $value)) {
            if (!is_string($value['catalog_key'])) throw new InvalidArgumentException('请选择有效的演示模板');
            $item = PptTemplateCatalog::detail($value['catalog_key']);
            return [
                'catalog_key'=>$item['key'], 'catalog_version'=>$item['version'], 'name'=>$item['name'],
                'theme'=>'business', 'frame'=>'classic', 'layouts'=>PptDeck::LAYOUTS,
            ];
        }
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
        if (isset($value['headings']) && is_array($value['headings'])) {
            foreach (array_slice($value['headings'],0,PptDeck::MAX_PAGES) as $raw) {
                $heading = [];
                foreach (['heading_x'=>[0,55],'heading_y'=>[0,65],'font_size'=>[16,56]] as $key=>[$min,$max]) {
                    if (is_numeric($raw[$key] ?? null)) $heading[$key] = max($min,min($max,(float)$raw[$key]));
                }
                $template['headings'][] = $heading;
            }
        }
        if (count($palette) === 4) $template['palette'] = $palette;
        return $template;
    }

    public static function remember(int $tenant, int $user, array $template): array
    {
        $json = json_encode($template,JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $where = ['tenant_id'=>$tenant,'user_id'=>$user,'fingerprint'=>hash('sha256',$json)];
        Db::name('aigc_ppt_template')->extra('IGNORE')->insert($where + ['definition'=>$json,'update_time'=>time()]);
        return $template + ['id'=>(int)Db::name('aigc_ppt_template')->where($where)->value('id')];
    }

    public static function library(int $tenant, int $user): array
    {
        $rows = Db::name('aigc_ppt_template')->where(['tenant_id'=>$tenant,'user_id'=>$user])->order('id','desc')->field('id,definition')->select()->toArray();
        return array_map(static fn($row) => PptImportedTemplate::summary(json_decode($row['definition'],true)) + ['id'=>(int)$row['id']],$rows);
    }

    public static function forget(int $tenant, int $user, int $id): array
    {
        Db::name('aigc_ppt_template')->where(['tenant_id'=>$tenant,'user_id'=>$user,'id'=>$id])->delete();
        return [];
    }

    public static function brief(array $options): string
    {
        return '语言、口吻、详略、写作要求和结构选项：'.json_encode(array_intersect_key($options,array_flip(['language','tone','verbosity','instructions','include_title','include_toc'])),JSON_UNESCAPED_UNICODE)
            ."。include_title 为 false 时第一页直接进入正文，include_toc 为 true 时预留目录页。";
    }
}
