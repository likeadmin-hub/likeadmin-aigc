<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_poster_remake;

use app\common\model\app\aigc_image\AigcImageTask;
use app\common\service\ai\StudioMediaInputService;
use app\common\service\app\AppAccessService;
use app\common\service\app\AppDisplayConfigService;
use app\common\service\app\aigc_image\AigcImageService;
use InvalidArgumentException;
use think\facade\Db;

final class PosterRemakeService
{
    public const APP = 'aigc_poster_remake';
    public const STYLE = 'poster_remake';
    private const SNAPSHOT = '_poster_remake';
    private const TEMPLATES = [
        'pop_print' => ['id' => 'pop_print', 'version' => 1, 'name' => '波普印刷拼贴', 'ratio' => '3:4'],
        'studio_still_life' => ['id' => 'studio_still_life', 'version' => 1, 'name' => '极简静物', 'ratio' => '3:4'],
        'pace_shift' => ['id' => 'pace_shift', 'version' => 1, 'name' => '运动活力', 'ratio' => '3:4'],
    ];
    private const PROMPT_VERSION = 2;
    private const DEFAULT_QUALITY = '2k';
    private const MAX_PRODUCTS = 9;
    private const REFERENCE_PROMPT = <<<'PROMPT'
先从参考海报提取版式规则：明确主次结构、商品的位置和占比、标题与正文的相对字号和对齐方式、留白、配色、光影、背景纹理以及装饰的位置与遮挡顺序。根据这组规则重建整幅画面，完整替换原海报中的商品。
保持主商品可辨识的真实轮廓、比例、颜色、材质、包装标识及关键文字。辅助商品按输入顺序安排，体量小于主商品，不遮挡主商品的关键信息。同一商品有不同视图时，用其共同特征确认包装与外观。
仅借用参考海报的设计关系。清除参考海报原有的商标、价格、活动日期、广告语、水印、签名和二维码。文案按用户提供的原文重排，文案缺失时可根据可见商品信息生成简短且准确的文字，或保留版式留白。控制画面边缘和文字安全区，保持标题、商品与装饰之间的层级和对比。
PROMPT;
    private const PRESET_PROMPT = <<<'PROMPT'
创作一张有复古丝网印刷和纸质拼贴质感的商品海报。主商品位于中下部，完整保留其真实轮廓、结构、比例、包装文字和可辨识标志。用黑白灰三色网点的大小与密度重建表面明暗，让商品呈现平面的印刷效果。可在少量结构区域使用贴合形状的哑光粉色色块。
顶部用一至三个贴合商品的全大写英文单词排成横跨画面的超粗无衬线标题。用一行倾斜的手写英文短语沿对角线穿过主标题，保留两层文字的可读性。商品周围放少量英文贴纸与短句，采用不对称但有节奏的编排，避开商品的标志和关键信息。
在商品后方与边缘放哑光粉色半调网点，靠近商品处密、外围疏，以实体网点模拟层次。用少量同色折线衬托商品；使用黑白灰、哑光粉与纸色保持统一。避免霓虹、平滑数字渐变、光晕、镜面高光、写实投影或普通灰阶照片效果。
新增标题、副标题和贴纸均使用自然、准确的英文。产品本身的商标和包装文字保持原语言。只有用户提供了真实署名时才在底部小字标注。省略未知日期、价格、功效、账号、二维码或其它无关品牌。文字避免拼写错误、乱码和随机字符，禁止水印。最终保持产品形状准确、英文字层清楚、黑白灰与哑光粉对比鲜明。
PROMPT;
    private const IMAGE_LIMITS = [
        'max_mb' => 10, 'mimes' => ['image/jpeg', 'image/png', 'image/webp'],
        'min_pixels' => 196, 'max_pixels' => 36000000, 'max_ratio' => 16,
    ];
    private const TEMPLATE_PROMPTS = [
        'pop_print' => self::PRESET_PROMPT,
        'studio_still_life' => '制作极简静物海报。以低饱和鼠尾草绿与暖白为基调，在柔和侧光下把商品居中置于低矮石台。上方留出细衬线主标题和小号说明，下方用细线分隔商品信息。色彩衬托商品真实材质，避免无关图形和臆造信息。',
        'pace_shift' => '制作运动感强的商品海报。用深墨色背景、亮黄绿切角色带和平行运动线形成对角构图。产品处于中部，角度富有动势且保持真实外轮廓。顶部用短而醒目的标题，底部留一行说明。背景避开商品关键部位，避免添加虚构认证、性能和参数。',
    ];
    private const RATIOS = ['1:1', '2:3', '3:4', '4:5', '4:3', '3:2', '16:9', '9:16'];

    public static function config(int $tenant, bool $admin = false): array
    {
        $models = self::models($tenant);
        $settings = self::settings($tenant);
        $catalog = PosterTemplateService::catalog($tenant, self::templateDefaults($settings));
        $templates = [];
        foreach (PosterTemplateService::covers($tenant, $catalog) as $template) {
            if ($template['status'] !== 1 || $template['cover_url'] === '') continue;
            $modelId = self::defaultModelId($models, $settings['model_id'], $template);
            if ($modelId === '') continue;
            $templates[] = array_intersect_key($template, array_flip([
                'id', 'version', 'name', 'description', 'ratio', 'quality', 'copy_enabled', 'cover_url',
            ])) + ['product_limit' => 1, 'model_id' => $modelId];
        }
        $data = [
            'display_config' => AppDisplayConfigService::detail($tenant, self::APP),
            'templates' => $templates,
            'models' => $models,
            'default_model_id' => self::defaultModelId($models, $settings['model_id']),
            'preset_model_id' => self::defaultModelId($models, $settings['model_id'], self::TEMPLATES['pop_print']),
            'default_quality' => self::DEFAULT_QUALITY,
            'max_products' => self::MAX_PRODUCTS,
        ];
        if ($admin) $data['generation_config'] = $settings;
        return $data;
    }

    private static function templateDefaults(array $settings): array
    {
        $defaults = [];
        $sort = 30;
        foreach (self::TEMPLATES as $id => $template) {
            $defaults[$id] = $template + [
                'description' => '', 'prompt' => $settings['template_prompts'][$id], 'quality' => self::DEFAULT_QUALITY,
                'cover_file_id' => 0, 'copy_enabled' => false, 'status' => 1, 'sort' => $sort,
            ];
            $sort -= 10;
        }
        return $defaults;
    }

    private static function templateOutputOptions(array $models): array
    {
        $options = [];
        foreach ($models as $model) {
            foreach ($model['specs'] as $spec) {
                $options[$spec['ratio']][$spec['quality']] = $spec['quality'];
            }
        }
        return array_map('array_values', $options);
    }

    public static function templateConfig(int $tenant): array
    {
        $catalog = PosterTemplateService::catalog($tenant, self::templateDefaults(self::settings($tenant)));
        return [
            'lists' => array_values(PosterTemplateService::covers($tenant, $catalog)),
            'output_options' => self::templateOutputOptions(self::models($tenant)),
        ];
    }

    public static function saveTemplate(int $tenant, array $params): string
    {
        return PosterTemplateService::save($tenant, $params, self::templateDefaults(self::settings($tenant)),
            self::templateOutputOptions(self::models($tenant)));
    }

    public static function removeTemplate(int $tenant, array $params): void
    {
        PosterTemplateService::remove($tenant, $params, self::templateDefaults(self::settings($tenant)));
    }

    public static function saveConfig(int $tenant, array $params): void
    {
        $generation = $params['generation_config'] ?? null;
        if ($generation !== null && !is_array($generation)) {
            throw new InvalidArgumentException('创作配置格式不正确');
        }
        Db::transaction(function () use ($tenant, $params, $generation): void {
            if ($generation !== null) {
                $scope = self::configScope($tenant);
                Db::name('tenant')->where('id', $tenant)->lock(true)->find();
                $row = Db::name('tenant_config')->where($scope)->find();
                $settings = self::decodeSettings((string)($row['value'] ?? ''));
                $modelId = self::text($generation + $settings, 'model_id', 100);
                if ($modelId !== '' && !in_array($modelId, array_column(self::configuredModels(self::models($tenant)), 'id'), true)) {
                    throw new InvalidArgumentException('请选择支持参考海报及商品图的已上架模型');
                }
                $templatePrompts = $generation['template_prompts'] ?? $settings['template_prompts'];
                if (!is_array($templatePrompts)) throw new InvalidArgumentException('模板提示词配置格式不正确');
                foreach (self::TEMPLATE_PROMPTS as $id => $default) {
                    $settings['template_prompts'][$id] = self::text($templatePrompts + $settings['template_prompts'], $id, 4000) ?: $default;
                }
                $settings = [
                    'model_id' => $modelId,
                    'reference_prompt' => self::text($generation + $settings, 'reference_prompt', 4000) ?: self::REFERENCE_PROMPT,
                    'template_prompts' => $settings['template_prompts'],
                ];
                $value = json_encode($settings, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
                if (strlen($value) > 65535) throw new InvalidArgumentException('创作配置总长度超出限制');
                $data = ['value' => $value, 'update_time' => time()];
                if ($row) Db::name('tenant_config')->where('id', $row['id'])->update($data);
                else Db::name('tenant_config')->insert($scope + $data + ['create_time' => time()]);
            }
            AppDisplayConfigService::saveFromConfigPayload($tenant, self::APP, $params);
        });
    }

    private static function configScope(int $tenant): array
    {
        return ['tenant_id' => $tenant, 'type' => self::APP, 'name' => 'generation'];
    }

    private static function settings(int $tenant): array
    {
        return self::decodeSettings((string)Db::name('tenant_config')->where(self::configScope($tenant))->value('value'));
    }

    private static function decodeSettings(string $value): array
    {
        $stored = json_decode($value, true);
        $settings = [
            'model_id' => (string)($stored['model_id'] ?? ''),
            'reference_prompt' => (string)($stored['reference_prompt'] ?? self::REFERENCE_PROMPT),
            'template_prompts' => self::TEMPLATE_PROMPTS,
        ];
        foreach ((array)($stored['template_prompts'] ?? []) as $id => $prompt) {
            if (isset(self::TEMPLATE_PROMPTS[$id]) && is_string($prompt)) $settings['template_prompts'][$id] = $prompt;
        }
        return $settings;
    }

    private static function configuredModels(array $models): array
    {
        return array_values(array_filter($models, static fn(array $model): bool => $model['max_references'] >= 2));
    }

    private static function defaultModelId(array $models, string $preferred, ?array $template = null): string
    {
        $ratio = $template['ratio'] ?? self::TEMPLATES['pop_print']['ratio'];
        $quality = strtolower($template['quality'] ?? self::DEFAULT_QUALITY);
        $eligible = $template ? array_values(array_filter($models, static fn(array $model): bool =>
            in_array($ratio, array_column($model['specs'], 'ratio'), true))) : self::configuredModels($models);
        $configured = array_column($eligible, null, 'id')[$preferred] ?? null;
        if (!$template && $configured) return $preferred;
        $firstMatch = '';
        foreach ($eligible as $model) {
            foreach ($model['specs'] as $spec) {
                if ($spec['ratio'] === $ratio && strtolower($spec['quality']) === $quality) {
                    if ($model['id'] === $preferred) return $preferred;
                    if ($firstMatch === '') $firstMatch = $model['id'];
                }
            }
        }
        return $firstMatch ?: ($configured['id'] ?? $eligible[0]['id'] ?? '');
    }

    private static function models(int $tenant): array
    {
        $rows = [];
        foreach (AigcImageService::marketModelOptions($tenant) as $model) {
            if (empty($model['available']) || empty($model['supports_reference_images']) || (int)$model['max_reference_images'] < 1) {
                continue;
            }
            $specs = [];
            foreach ($model['skus'] as $sku) {
                foreach ($sku['quality_options'] as $quality) {
                    foreach (array_intersect(self::RATIOS, $sku['ratio_options']) as $ratio) {
                        $specs[] = ['sku_id' => (int)$sku['market_sku_id'], 'quality' => (string)$quality, 'ratio' => $ratio];
                    }
                }
            }
            if ($specs) {
                $rows[] = ['id' => (string)$model['id'], 'name' => (string)$model['name'], 'product_id' => (int)$model['market_product_id'],
                    'max_references' => (int)$model['max_reference_images'], 'specs' => $specs];
            }
        }
        return $rows;
    }

    public static function estimate(int $tenant, int $user, array $params): array
    {
        [$request, $snapshot] = self::prepare($tenant, $user, $params);
        return self::quote($tenant, $request, $snapshot);
    }

    public static function generate(int $tenant, int $user, array $params): array
    {
        if (AppAccessService::assertTenantCanUse($tenant, self::APP, $user) !== null) {
            throw new InvalidArgumentException('应用当前不可用');
        }
        $key = $params['batch_key'] ?? '';
        if (!is_string($key) || !preg_match('/^[a-zA-Z0-9_-]{16,120}$/D', $key)) {
            throw new InvalidArgumentException('提交标识无效，请重新提交');
        }
        if ($existing = AigcImageService::existingMarketSubmission($tenant, $user, ['batch_key' => $key], self::APP)) {
            return self::submission($existing);
        }
        [$request, $snapshot] = self::prepare($tenant, $user, $params);
        $quote = self::quote($tenant, $request, $snapshot);
        if (!is_string($params['quote_key'] ?? null) || !hash_equals($quote['quote_key'], $params['quote_key'])) {
            throw new InvalidArgumentException('预计点数已变化，请重新估价后确认');
        }
        $result = AigcImageService::generateMarketModelWithBillingOverride(
            $tenant, $user, $request + ['batch_key' => $key], [], self::APP, null, [self::SNAPSHOT => $snapshot]
        );
        return self::submission($result);
    }

    private static function submission(array $result): array
    {
        return ['task_id' => (int)$result['task_id'], 'status' => (string)($result['status'] ?? 'running')];
    }

    private static function quote(int $tenant, array $request, array $snapshot): array
    {
        $quote = AigcImageService::estimateMarketModel($tenant, $request, [], self::APP);
        $key = hash('sha256', json_encode([
            $snapshot, $request['prompt'], $request['reference_images'], $request['market_sku_id'],
            $quote['price_source'], $quote['user_charge_points'], $quote['tenant_cost_points'],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        return ['quote_key' => $key, 'user_charge_points' => $quote['user_charge_points']];
    }

    private static function prepare(int $tenant, int $user, array $params): array
    {
        $mode = $params['mode'] ?? '';
        if (!in_array($mode, ['reference', 'preset'], true)) {
            throw new InvalidArgumentException('请选择海报创作方式');
        }
        $settings = self::settings($tenant);
        $parentId = max(0, (int)($params['parent_task_id'] ?? 0));
        $parent = $parentId ? self::ownedTask($tenant, $user, $parentId) : null;
        $previous = (array)($parent['provider_params_json'][self::SNAPSHOT] ?? []);
        $template = null;
        if ($mode === 'preset') {
            $templateId = self::text($params, 'template_id', 100);
            $template = $parent ? ($previous['template'] ?? null)
                : PosterTemplateService::find($tenant, $templateId, self::templateDefaults($settings));
            if (!$template || (!$parent && $template['status'] !== 1) || $templateId !== $template['id']
                || (int)($params['template_version'] ?? 0) !== $template['version']) {
                throw new InvalidArgumentException('海报模板已更新，请重新选择');
            }
        }
        $source = $mode === 'reference' ? self::text($params, 'reference_image', 1000) : '';
        $products = $params['product_images'] ?? [self::text($params, 'product_image', 1000)];
        $maxProducts = $mode === 'reference' ? self::MAX_PRODUCTS : 1;
        if (!is_array($products) || !array_is_list($products) || count($products) > $maxProducts) {
            throw new InvalidArgumentException('商品图数量超出限制');
        }
        $products = array_map(static fn($value): string => self::text(['product' => $value], 'product', 1000), $products);
        if (!$products || in_array('', $products, true) || ($mode === 'reference' && $source === '')) {
            throw new InvalidArgumentException('请补齐海报和商品素材');
        }
        $input = $mode === 'reference' ? [$source, ...$products] : $products;
        $models = self::models($tenant);
        $modelId = self::text($params, 'model_id', 100) ?: self::defaultModelId($models, $settings['model_id'], $template);
        $sku = (int)($params['sku_id'] ?? 0);
        $quality = self::text($params, 'quality', 32);
        $ratio = self::text($params, 'ratio', 12);
        $model = array_column($models, null, 'id')[$modelId] ?? null;
        $spec = ['sku_id' => $sku, 'quality' => $quality, 'ratio' => $ratio];
        if (!$model || $model['max_references'] < count($input) || !in_array($spec, $model['specs'], true)
            || ($template && $ratio !== $template['ratio'])) {
            throw new InvalidArgumentException('当前模型或输出规格不可用，请重新选择');
        }

        $images = StudioMediaInputService::validateImages(
            $tenant, $user, array_map(static fn(string $uri): array => ['uri' => $uri], $input), count($input), self::IMAGE_LIMITS
        );
        $uris = array_column($images, 'uri');
        if (count(array_unique($uris)) !== count($uris)) {
            throw new InvalidArgumentException('请勿重复添加相同素材');
        }
        $snapshot = [
            'mode' => $mode, 'template' => $template ? PosterTemplateService::snapshot($template) : null, 'title' => self::text($params, 'title', 40),
            'selling_points' => self::text($params, 'selling_points', 100),
            'model_id' => $modelId, 'sku_id' => $sku, 'quality' => $quality, 'ratio' => $ratio,
            'parent_task_id' => $parentId, 'prompt_version' => self::PROMPT_VERSION,
        ];
        $requirements = self::text($params, 'requirements', 600);
        if ($template && empty($template['copy_enabled']) && $requirements !== '') {
            throw new InvalidArgumentException('当前模板不支持补充要求');
        }
        if ($requirements !== '') $snapshot['requirements'] = $requirements;
        if ($parent) {
            $comparable = array_diff_key($snapshot, ['parent_task_id' => true, 'prompt_version' => true]);
            $previousInputs = array_intersect_key($previous, $comparable);
            ksort($comparable);
            ksort($previousInputs);
            if ($comparable !== $previousInputs
                || ($snapshot['requirements'] ?? '') !== ($previous['requirements'] ?? '') || $uris !== (array)$parent['reference_images']) {
                throw new InvalidArgumentException('历史素材或规格已变化，请重新编辑');
            }
            $snapshot['prompt_version'] = (int)$previous['prompt_version'];
            $prompt = (string)$parent['prompt'];
        } else {
            $prompt = self::prompt($snapshot, $template['prompt'] ?? $settings['reference_prompt'], count($products));
        }
        return [[
            'style' => self::STYLE, 'model_id' => $modelId, 'market_product_id' => $model['product_id'],
            'market_sku_id' => $sku, 'quality' => $quality, 'ratio' => $ratio, 'quantity' => 1,
            'prompt' => $prompt, 'reference_images' => $uris,
        ], $snapshot];
    }

    private static function text(array $params, string $key, int $limit): string
    {
        $value = $params[$key] ?? '';
        if (!is_string($value) || mb_strlen($value) > $limit) {
            throw new InvalidArgumentException('输入内容格式或长度不正确');
        }
        return trim($value);
    }

    private static function prompt(array $snapshot, string $instruction, int $productCount): string
    {
        $reference = $snapshot['mode'] === 'reference';
        $roles = $reference ? '图1是参考海报。图2是主商品。' : '图1是主商品（商品槽位1）。';
        if ($reference && $productCount > 1) {
            $roles .= $productCount === 2 ? '图3是辅助商品。' : '图3至图'.($productCount + 1).'按顺序为辅助商品。';
        }
        $copy = array_filter([
            '标题' => $snapshot['title'], '卖点' => $snapshot['selling_points'], '补充要求' => $snapshot['requirements'] ?? '',
        ], static fn(string $value): bool => $value !== '');
        $prompt = "生成一张画幅为{$snapshot['ratio']}的商品广告海报。\n{$roles}\n{$instruction}\n"
            .'保留当前商品的包装及真实标识。商品原有包装文字保持原样，正文清晰可读。文案依据可见商品及用户提供的事实，避免虚构品牌、功效、价格、时间、署名和二维码。';
        if ($copy) {
            $prompt .= "\n将以下内容作为当前商品的新文案和排版要求，保留明确提供的原文及语言："
                .json_encode($copy, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        }
        return $prompt;
    }

    public static function tasks(int $tenant, int $user, array $params, bool $includeUpstreamTaskId = false): array
    {
        $search = array_intersect_key($params, array_flip(['page_no', 'page_size', 'status', 'user_keyword']));
        $data = AigcImageService::taskLists($tenant, $user, $search + ['style' => self::STYLE, 'page_no' => 1, 'page_size' => 20]);
        $data['lists'] = self::publicTasks($tenant, $data['lists'], $includeUpstreamTaskId);
        return $data;
    }

    public static function detail(int $tenant, int $user, int $id, bool $includeUpstreamTaskId = false): array
    {
        self::ownedTask($tenant, $user, $id);
        return self::publicTasks($tenant, [AigcImageService::taskDetail($tenant, $id, $user)], $includeUpstreamTaskId)[0];
    }

    private static function ownedTask(int $tenant, int $user, int $id): AigcImageTask
    {
        $query = AigcImageTask::where(['tenant_id' => $tenant, 'id' => $id, 'style' => self::STYLE, 'delete_time' => 0]);
        if ($user > 0) $query->where('user_id', $user);
        $task = $query->find();
        if (!$task || !is_array($task['provider_params_json'][self::SNAPSHOT] ?? null)) {
            throw new InvalidArgumentException('海报任务不存在');
        }
        return $task;
    }

    private static function publicTasks(int $tenant, array $tasks, bool $includeUpstreamTaskId): array
    {
        $templates = [];
        foreach ($tasks as $task) {
            $template = $task['provider_params_json'][self::SNAPSHOT]['template'] ?? null;
            if ($template) $templates[$task['id']] = $template;
        }
        $covers = PosterTemplateService::covers($tenant, $templates);
        return array_map(static function (array $task) use ($covers, $includeUpstreamTaskId): array {
            $data = self::publicTask($task, $covers[$task['id']]['cover_url'] ?? '');
            if ($includeUpstreamTaskId) $data['provider_task_id'] = (string)($task['provider_task_id'] ?? '');
            return $data;
        }, $tasks);
    }

    private static function publicTask(array $task, string $cover): array
    {
        $data = array_intersect_key($task, array_flip([
            'id', 'user_id', 'user_nickname', 'status', 'create_time', 'reference_images', 'reference_image_urls',
            'user_charge_points', 'model_name', 'generation_task',
        ]));
        $data['inputs'] = (array)($task['provider_params_json'][self::SNAPSHOT] ?? []);
        if (!empty($data['inputs']['template'])) {
            unset($data['inputs']['template']['cover_file_id']);
            $data['inputs']['template']['cover_url'] = $cover;
        }
        $data['results'] = array_map(
            static fn(array $row): array => array_intersect_key($row, array_flip(['id', 'image_url', 'width', 'height'])),
            $task['results'] ?? []
        );
        return $data;
    }

    public static function deleteTask(int $tenant, int $user, int $id): void
    {
        $task = self::ownedTask($tenant, $user, $id);
        if (!in_array($task['status'], ['success', 'failed', 'canceled'], true)) {
            throw new InvalidArgumentException('任务处理中，请稍后再删除');
        }
        AigcImageService::deleteTask($tenant, $id, $user);
    }
}
