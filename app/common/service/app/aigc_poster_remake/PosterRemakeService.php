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
        'pop_print' => ['id' => 'pop_print', 'version' => 3, 'name' => '波普印刷拼贴', 'ratio' => '3:4', 'copy_enabled' => true],
        'studio_still_life' => ['id' => 'studio_still_life', 'version' => 1, 'name' => '极简静物', 'ratio' => '3:4'],
        'pace_shift' => ['id' => 'pace_shift', 'version' => 1, 'name' => '运动活力', 'ratio' => '3:4'],
    ];
    private const PRESET_PROMPT_VERSION = 2;
    private const REFERENCE_PROMPT_VERSION = 4;
    private const DEFAULT_QUALITY = '2k';
    private const MAX_PRODUCTS = 1;
    private const LEGACY_REFERENCE_DEFAULT_HASHES = [
        'ffc079fb9e5438dd78e0e2955db1e38a78ebd650c2c85c5ee80d8272e66a53d7',
        '8233d554bed5c1f4e7db6f0017977b52a883bb0d1991ff2eea01a139f6d285f3',
    ];
    private const REFERENCE_PROMPT = <<<'PROMPT'
延续参考海报的画面层级、留白、光影和背景质感。按新主体的形状与比例适配原主体区域，沿用文字与主体之间的图层和遮挡关系。
PROMPT;
    private const REFERENCE_REPLACEMENT_RULES = <<<'PROMPT'
图1是待编辑的海报。图2是替换主体的唯一来源，可以是人物或物品。
第一步：先判断图1的广告主体是什么，再识别图2要替换进去的主体。结合视觉焦点、清晰度、构图、占比和标题指向确定主体；将背景路人、虚化或局部入镜的人、道具与真正的广告主体区分开。海报以居中模特为视觉焦点时，即使展示模特身上的衣物，也把模特整个人判为主体。
第二步：按判断结果执行原位替换。
· 人物主体：移除图1主体的完整人物，包括可见的脸、头发、身体、衣服和配饰。图2有明确人物时，使用图2的整个人物，保持其脸部特征、发型、体型、服装及配饰，适配原主体所在区域的透视、尺度、受光与遮挡。不要保留图1模特的头脸或身体，不做换装、换脸或人物拼接。图2只有物品时，用该物品占据原主体区域，画面中不保留原模特，也不补造新模特。
· 物品主体：完整移除图1的原物品及其可见部件、投影和倒影，把图2的主体放入原位置。图2的物品应保留可辨识的形状、颜色、材质、包装和标识。保留图1里与主体无关的背景、道具和陪衬人物。
· 未见明确的视觉主体时，沿用图1版式中留给视觉元素的位置来放置图2主体，保留文字与背景。
第三步：图1中独立于原主体的可读文字默认原样保留，包括标题、正文和装饰文字。保持原词、大小写、语言、换行、字号层级、颜色、位置以及与主体的前后遮挡。仅在用户明确要求时修改指定的文字。旧主体本身携带的文字和标识随主体一起替换。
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
            ])) + ['product_limit' => self::MAX_PRODUCTS, 'model_id' => $modelId];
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
        $referencePrompt = (string)($stored['reference_prompt'] ?? '');
        // The admin form previously persisted the bundled default alongside model changes.
        if ($referencePrompt === '' || in_array(hash('sha256', $referencePrompt), self::LEGACY_REFERENCE_DEFAULT_HASHES, true)) {
            $referencePrompt = self::REFERENCE_PROMPT;
        }
        $settings = [
            'model_id' => (string)($stored['model_id'] ?? ''),
            'reference_prompt' => $referencePrompt,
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
        $source = $mode === 'reference' ? self::text($params, 'reference_image', 1000) : '';
        $products = $params['product_images'] ?? [$params['product_image'] ?? ''];
        if (!is_array($products) || !array_is_list($products) || count($products) > self::MAX_PRODUCTS) {
            throw new InvalidArgumentException('商品图只支持上传一张');
        }
        $product = self::text(['product' => $products[0] ?? ''], 'product', 1000);
        if ($product === '' || ($mode === 'reference' && $source === '')) {
            throw new InvalidArgumentException('请补齐海报和商品素材');
        }
        $input = $mode === 'reference' ? [$source, $product] : [$product];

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
            'parent_task_id' => $parentId,
            'prompt_version' => $mode === 'reference' ? self::REFERENCE_PROMPT_VERSION : self::PRESET_PROMPT_VERSION,
        ];
        $requirements = self::text($params, 'requirements', 600);
        if ($template && empty($template['copy_enabled']) && $requirements !== '') {
            throw new InvalidArgumentException('当前模板不支持补充要求');
        }
        if ($requirements !== '') $snapshot['requirements'] = $requirements;
        $prompt = null;
        if ($parent) {
            $comparable = array_diff_key($snapshot, ['parent_task_id' => true, 'prompt_version' => true]);
            $previousInputs = array_intersect_key($previous, $comparable);
            ksort($comparable);
            ksort($previousInputs);
            if ($comparable !== $previousInputs
                || ($snapshot['requirements'] ?? '') !== ($previous['requirements'] ?? '') || $uris !== (array)$parent['reference_images']) {
                throw new InvalidArgumentException('历史素材或规格已变化，请重新编辑');
            }
            $previousVersion = (int)($previous['prompt_version'] ?? 0);
            if ($mode === 'preset' || $previousVersion >= self::REFERENCE_PROMPT_VERSION) {
                $snapshot['prompt_version'] = $previousVersion;
                $prompt = (string)$parent['prompt'];
            }
        }
        $prompt ??= self::prompt($snapshot, $template['prompt'] ?? $settings['reference_prompt']);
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

    private static function prompt(array $snapshot, string $instruction): string
    {
        $reference = $snapshot['mode'] === 'reference';
        $roles = $reference ? self::REFERENCE_REPLACEMENT_RULES : '图1是主商品（商品槽位1）。';
        $copy = array_filter([
            '标题' => $snapshot['title'], '卖点' => $snapshot['selling_points'], '补充要求' => $snapshot['requirements'] ?? '',
        ], static fn(string $value): bool => $value !== '');
        $prompt = "生成一张画幅为{$snapshot['ratio']}的商品广告海报。\n{$roles}\n{$instruction}";
        if (!$reference) {
            $prompt .= "\n保留当前商品的包装及真实标识。商品原有包装文字保持原样，正文清晰可读。文案依据可见商品及用户提供的事实，避免虚构品牌、功效、价格、时间、署名和二维码。";
        }
        if ($copy) {
            $prompt .= ($reference
                ? "\n按下列用户要求执行明确指定的改动，未指定修改的原海报文案继续保留："
                : "\n将以下内容作为当前商品的新文案和排版要求，保留明确提供的原文及语言：")
                .json_encode($copy, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        }
        if ($reference) {
            $prompt .= "\n最终检查（主体替换规则优先）：图2主体已经原位替换图1主体，原主体未残留在任何位置。两张图的主体均为人物时，成品的脸、发型、身体及着装均来自图2人物。图1中未要求改动的独立文字仍可读，海报版式和文字层级仍清楚。只输出最终成品图。";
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
