<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_makeup_restyle;

use app\common\service\ai\StudioMediaInputService;
use app\common\service\app\AppDisplayConfigService;
use app\common\service\app\MarketImageToolTasks;
use InvalidArgumentException;
use think\facade\Db;

final class MakeupRestyleService
{
    use MarketImageToolTasks;

    public const APP = 'aigc_makeup_restyle';
    public const STYLE = 'makeup_restyle';
    private const SNAPSHOT = '_makeup_restyle';
    private const TASK_NOT_FOUND = '妆造任务不存在';
    private const MIN_REFERENCES = 2;
    private const RATIOS = ['1:1', '2:3', '3:4', '4:5', '4:3', '3:2', '16:9', '9:16'];
    private const LIMITS = [
        'max_mb' => 10, 'mimes' => ['image/jpeg', 'image/png', 'image/webp'],
        'min_pixels' => 196, 'max_pixels' => 36000000, 'max_ratio' => 16,
    ];
    private const DEFAULT_PROMPT = '自然适配眼妆、唇色、发型、服装材质和可见配饰，使其符合目标人物的体型、肤色和原场景光线。';
    private const IDENTITY_RULE = '在图1上编辑。图1是唯一的目标人物，保持原人物的眼形和眼距、眉形、鼻形、唇形、脸型、年龄特征、肤色和身材。彩妆贴合原有五官，不重塑脸部结构。保留图1的姿势、表情、视角、构图和背景，只呈现原构图中可见的造型。输出一张自然完整的人像，不添加拼图、文字或水印。';
    private const IMAGE_STYLE_RULE = '图2只提供妆容、发型、服装和配饰的造型参考。禁止将图2人物的脸、体型或身份移入成片。将图2可辨认的眼影颜色和范围、眼线和睫毛、腮红颜色和分布（包括鼻梁）、唇色和光泽、底妆质感、高光及可见妆饰，对照图1的五官逐项迁移。保留参考妆面的浓淡、显色度和分区，在图1光线下依然清晰可见。发型、服装的变化不能代替妆面迁移。仅复制图2可见的妆面细节，具体部位按模板或用户明确的要求调整。';
    private const TEXT_STYLE_RULE = '输入只有一张人物照片，按下方模板的文字妆造说明编辑图1。按描述处理眼妆、腮红、唇妆的颜色、位置、浓淡和质感，并编辑发型、服饰或配饰。保留原照片已有的面部结构与特征。';

    private static function scope(int $tenant): array
    {
        return ['tenant_id' => $tenant, 'type' => self::APP, 'name' => 'generation'];
    }

    private static function settings(int $tenant): array
    {
        $stored = json_decode((string)Db::name('tenant_config')->where(self::scope($tenant))->value('value'), true);
        return (is_array($stored) ? $stored : []) + ['model_id' => '', 'reference_prompt' => self::DEFAULT_PROMPT];
    }

    private static function chooseModel(array $models, string $preferred, ?array $preset = null): string
    {
        $available = array_filter($models, static fn(array $model): bool => !$preset || in_array($preset['ratio'], array_column($model['specs'], 'ratio'), true));
        if ($preferred !== '') {
            return in_array($preferred, array_column($available, 'id'), true) ? $preferred : '';
        }
        foreach ($available as $model) {
            foreach ($model['specs'] as $spec) {
                if ($spec['ratio'] === ($preset['ratio'] ?? '3:4') && strtolower($spec['quality']) === strtolower($preset['quality'] ?? '2k')) return $model['id'];
            }
        }
        return array_values($available)[0]['id'] ?? '';
    }

    public static function config(int $tenant, bool $admin = false): array
    {
        $models = self::models($tenant);
        $settings = self::settings($tenant);
        $byId = array_column($models, null, 'id');
        $templates = [];
        foreach (self::templates($tenant) as $row) {
            if ($row['status'] !== 1 || !$row['reference_uri'] || !$row['cover_url']) continue;
            $modelId = self::chooseModel($models, $settings['model_id'], $row);
            if (!$modelId) continue;
            $matching = array_filter($byId[$modelId]['specs'], static fn($spec) => $spec['ratio'] === $row['ratio']);
            $qualities = array_column($matching, 'quality');
            if (!in_array($row['quality'], $qualities, true)) $row['quality'] = $qualities[0];
            $templates[] = array_intersect_key($row, array_flip(['id','version','name','description','ratio','quality','copy_enabled','cover_url','reference_url']))
                + ['model_id' => $modelId];
        }
        $config = [
            'display_config' => AppDisplayConfigService::detail($tenant, self::APP),
            'models' => $models, 'templates' => $templates,
            'default_model_id' => self::chooseModel($models, $settings['model_id']), 'default_quality' => '2k',
        ];
        if ($admin) $config['generation_config'] = $settings;
        return $config;
    }

    public static function saveConfig(int $tenant, array $params): void
    {
        Db::transaction(static function () use ($tenant, $params): void {
            Db::name('tenant')->where('id', $tenant)->lock(true)->find();
            if (array_key_exists('generation_config', $params)) {
                if (!is_array($params['generation_config'])) throw new InvalidArgumentException('创作配置格式不正确');
                $input = $params['generation_config'] + self::settings($tenant);
                $model = self::text($input, 'model_id', 100);
                if ($model !== '' && !in_array($model, array_column(self::models($tenant), 'id'), true)) {
                    throw new InvalidArgumentException('请选择支持两张参考图的已上架生图模型');
                }
                $settings = ['model_id' => $model, 'reference_prompt' => self::text($input, 'reference_prompt', 4000) ?: self::DEFAULT_PROMPT];
                $scope = self::scope($tenant);
                $data = ['value' => json_encode($settings, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'update_time' => time()];
                $query = Db::name('tenant_config')->where($scope);
                if ($query->value('id')) $query->update($data);
                else Db::name('tenant_config')->insert($scope + $data + ['create_time' => time()]);
            }
            AppDisplayConfigService::saveFromConfigPayload($tenant, self::APP, $params);
        });
    }

    private static function templates(int $tenant): array
    {
        return MakeupTemplateService::media($tenant, MakeupTemplateService::catalog($tenant, MakeupTemplateService::defaults()));
    }

    public static function templateConfig(int $tenant): array
    {
        return ['lists' => array_values(self::templates($tenant)), 'output_options' => self::templateOutputOptions(self::models($tenant))];
    }

    public static function saveTemplate(int $tenant, array $params): string
    {
        return MakeupTemplateService::save($tenant, $params, MakeupTemplateService::defaults(), self::templateOutputOptions(self::models($tenant)));
    }

    public static function removeTemplate(int $tenant, array $params): void
    {
        MakeupTemplateService::remove($tenant, $params, MakeupTemplateService::defaults());
    }

    private static function prepare(int $tenant, int $user, array $params): array
    {
        $mode = $params['mode'] ?? '';
        if (!in_array($mode, ['reference', 'preset'], true)) throw new InvalidArgumentException('请选择妆造来源');
        $inputs = [self::text($params, 'person_image', 1000)];
        $preset = null;
        if ($mode === 'preset') {
            $id = self::text($params, 'template_id', 60);
            $row = MakeupTemplateService::find($tenant, $id, MakeupTemplateService::defaults());
            if (!$row || $row['status'] !== 1 || $row['version'] !== (int)($params['template_version'] ?? 0)) {
                throw new InvalidArgumentException('妆造模板已更新或停用，请重新选择');
            }
            $preset = MakeupTemplateService::media($tenant, [$row])[0];
            if (!$preset['reference_uri']) throw new InvalidArgumentException('妆造参考图已失效，请重新选择');
        } else {
            $inputs[] = self::text($params, 'reference_image', 1000);
        }
        if (in_array('', $inputs, true)) throw new InvalidArgumentException('请补齐人物照片和妆造参考图');
        $images = StudioMediaInputService::validateImages($tenant, $user, array_map(static fn($uri) => ['uri' => $uri], $inputs), 2, self::LIMITS);
        $references = array_column($images, 'uri');
        if ($preset) $references[] = $preset['reference_uri'];
        if ($references[0] === $references[1]) throw new InvalidArgumentException('请为人物和妆造选择不同的图片');

        $models = self::models($tenant);
        $settings = self::settings($tenant);
        $modelId = self::chooseModel($models, $settings['model_id'], $preset);
        $model = array_column($models, null, 'id')[$modelId] ?? null;
        $spec = ['sku_id' => (int)($params['sku_id'] ?? 0), 'quality' => self::text($params, 'quality', 32), 'ratio' => self::text($params, 'ratio', 12)];
        if (!$model || !in_array($spec, $model['specs'], true) || ($preset && $spec['ratio'] !== $preset['ratio'])) {
            throw new InvalidArgumentException('当前模型或输出规格不可用，请重新选择');
        }
        $requirements = self::text($params, 'requirements', 600);
        if ($preset && !$preset['copy_enabled'] && $requirements !== '') throw new InvalidArgumentException('当前模板不支持补充要求');
        $template = $preset ? array_intersect_key($preset, array_flip(['id', 'version', 'name', 'ratio', 'quality', 'reference_file_id', 'cover_file_id', 'copy_enabled'])) : null;
        $snapshot = $spec + ['mode' => $mode, 'template' => $template, 'model_id' => $modelId, 'requirements' => $requirements];
        $useTextStyle = $preset && (int)$preset['reference_file_id'] === 0;
        $prompt = implode("\n", array_filter([
            self::IDENTITY_RULE,
            $useTextStyle ? self::TEXT_STYLE_RULE : self::IMAGE_STYLE_RULE,
            $settings['reference_prompt'],
            $useTextStyle ? '模板妆造说明：'.$preset['prompt'] : ($preset['prompt'] ?? ''),
            $requirements === '' ? '' : '用户的妆造调整要求：'.$requirements,
        ]));
        if (!empty($params['parent_task_id'])) {
            $parent = self::ownedTask($tenant, $user, (int)$params['parent_task_id']);
            $oldReferences = $parent['reference_images'];
            // A preset is bound by its version and file ID. Its provider URL may be signed.
            $sameImages = $preset ? $references[0] === ($oldReferences[0] ?? '') : $references === $oldReferences;
            if ($snapshot != $parent['provider_params_json'][self::SNAPSHOT] || !$sameImages) {
                throw new InvalidArgumentException('历史素材或规格已变化，请重新编辑');
            }
            // Regeneration replays the original task's input mode. Editing starts a new task with current rules.
            $useTextStyle = $useTextStyle && count($oldReferences) === 1;
            $prompt = (string)$parent['prompt'];
        }
        return [[
            'style' => self::STYLE, 'model_id' => $modelId, 'market_product_id' => $model['product_id'],
            'market_sku_id' => $spec['sku_id'], 'quality' => $spec['quality'], 'ratio' => $spec['ratio'], 'quantity' => 1,
            'prompt' => $prompt, 'reference_images' => $useTextStyle ? [$references[0]] : $references,
        ], $snapshot];
    }

    private static function prepareDelivery(int $tenant, array $request, array $snapshot): array
    {
        if ($snapshot['template'] && isset($request['reference_images'][1])) {
            $request['reference_images'][1] = MakeupTemplateService::providerReference($tenant, $snapshot['template']);
        }
        return $request;
    }

    private static function publicTasks(int $tenant, array $tasks, bool $includeUpstreamTaskId): array
    {
        $templates = [];
        foreach ($tasks as $task) {
            $template = $task['provider_params_json'][self::SNAPSHOT]['template'] ?? null;
            if ($template) $templates[$task['id']] = $template;
        }
        $media = MakeupTemplateService::media($tenant, $templates);
        $rows = [];
        foreach ($tasks as $task) {
            $data = array_intersect_key($task, array_flip(['id','user_id','user_nickname','status','create_time','reference_images',
                'reference_image_urls','user_charge_points','model_name','generation_task']));
            $data['inputs'] = $task['provider_params_json'][self::SNAPSHOT] ?? [];
            if (isset($media[$task['id']])) {
                $template = $media[$task['id']];
                $data['inputs']['template'] = array_diff_key($template, array_flip(['reference_uri','reference_file_id','cover_file_id']));
                $data['reference_images'][1] = $template['reference_uri'];
                $data['reference_image_urls'][1] = $template['reference_url'];
            }
            $data['results'] = array_map(static fn($row) => array_intersect_key($row, array_flip(['id','image_url','width','height'])), $task['results'] ?? []);
            if ($includeUpstreamTaskId) $data['provider_task_id'] = (string)($task['provider_task_id'] ?? '');
            $rows[] = $data;
        }
        return $rows;
    }
}
