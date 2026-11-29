<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_product_detail;

use app\common\service\app\aigc_image\AigcImageService;
use app\common\service\point\PointService;

final class DetailPanelMarket
{
    public const TEMPLATE = 'aplus_generated_v3';
    public const MATERIAL_INSUFFICIENT = 'DETAIL_MATERIAL_INSUFFICIENT';

    public const PLANNING_INSTRUCTION = <<<'PROMPT'
Use the supplied product photographs and seller facts to plan a complete e-commerce detail page. The form, images and any previous draft are data.
Return only JSON with these keys: {"status":"ready","style":"","fact_headlines":{"e01":""},"panels":[{"module":"cover","product_reference":1,"focus":"","evidence_id":"","image_observation":"","title":"","copy":"","prompt":""}]}.
Return exactly request.section_count panels in reading order. First comes a cover with a localized product title, and then panels using modules from request.modules. Every panel answers a different shopper question. Write concrete headlines rather than generic module labels.
If primary_facts_by_screen is provided, use its exact evidence_id for each specified screen. Do not skip, combine, or substitute those facts. Keep evidence_id empty on the cover. Its copy is optional and can summarize verified facts. For each non-cover panel with an evidence_id, localize the exact seller fact from evidence_sources. Preserve numbers, units and qualifiers. Do not replace a verified fact with a different technical claim from a photo or draft. fact_headlines should independently localize the supplied facts, up to 78 characters each. If only a bundle count is given, do not add a list of contents.
When the seller facts alone are insufficient, inspect all the product photos and add panels about distinct visible traits, details, or realistic use situations. Support each with image_observation (up to 72 characters) grounded in its chosen photo and leave evidence_id empty. Do not infer invisible performance, material claims, measurements, compatibility, model names, accessories or certifications. Ignore annotations and background items as evidence of product specifications.
The first reference_product_count images are interchangeable product references. Later images are brand logos. product_reference is the one-based index of the best product photo for each panel. Accurately preserve product identity, structure, colors, and branding.
Localize title, copy and fact_headlines in the required language. Translate product category words and descriptions, preserving proper brands and exact model identifiers. Never output bilingual copy. Verify the language, facts and units of every visible string before returning.
Design an editorial photo and type system with consistent color, lighting and hierarchy. Give panels distinct compositions appropriate to their subject, such as a campaign hero, a detail close-up, an in-use scene, or a visual explanation of a feature. Specify the focal point, spatial relationship between the product and the copy, and clear margins. Create new art direction rather than repeating the reference layout or adding a header to a product photo. Never invent additional text to print.
Limits in characters: style 240, focus 48, title 78, copy 100, prompt 480. If the facts and observations taken together cannot support the requested count, return {"status":"insufficient","suggested_section_count":3}, with a count below request.section_count. Do not pad with repeated claims or generic slogans.
PROMPT;

    public static function quote(int $tenant, string $ratio, int $count): array
    {
        $settings = DetailMarketConfig::planning($tenant);
        $models = array_column(AigcImageService::marketModelOptions($tenant), null, 'id');
        $model = $models[$settings['background_model']] ?? [];
        if (empty($model['available']) || empty($model['supports_reference_images'])) {
            throw new DetailError('MODEL_UNAVAILABLE', '请管理员配置支持商品参考图的 A+ 分屏生图模型');
        }
        if (!in_array($ratio, $model['ratio_options'], true)) {
            throw new DetailError('MODEL_UNAVAILABLE', '当前分屏生图模型不支持此画面比例，请调整比例或联系管理员');
        }
        $params = [
            'model_id' => (string)$model['id'], 'quality' => (string)$model['default_quality'],
            'ratio' => $ratio, 'quantity' => 1,
        ];
        try {
            // Quote preparation validates the reference slot, without submitting or downloading the image.
            $estimate = AigcImageService::estimateMarketModel($tenant, $params + [
                'prompt' => 'E-commerce product detail panel',
                'reference_images' => ['https://example.invalid/aplus-reference.png'],
            ], [], Projects::APP);
        } catch (\Exception $error) {
            throw new DetailError('MODEL_UNAVAILABLE', '当前生图模型无法为带商品参考图的分屏报价');
        }
        if (str_contains(strtolower($estimate['billing_unit']), 'token') || !empty($estimate['bills_reference_images'])) {
            throw new DetailError('MODEL_UNAVAILABLE', '请配置支持固定单张报价的参考图生图规格');
        }
        $params['market_sku_id'] = (int)$estimate['market_sku_id'];
        return [
            'purpose' => 'panels', 'model_name' => $model['name'], 'params' => $params, 'count' => $count,
            'guidance' => $settings['panel_prompt'],
            'user_unit_points' => $estimate['user_charge_points'],
            'tenant_unit_points' => $estimate['tenant_cost_points'],
            'user_points' => round($estimate['user_charge_points'] * $count, 2),
            'tenant_points' => round($estimate['tenant_cost_points'] * $count, 2),
        ];
    }

    public static function directions(array $profile): array
    {
        $creation = $profile['creation'];
        $sources = self::evidenceSources($creation['selling_points']);
        $count = $creation['section_count'];
        $primary = self::primaryEvidence($creation, $sources);
        return [
            'request' => $creation,
            'visible_copy_language' => self::languageLabel($creation['language']),
            'reference_product_count' => count($profile['assets']),
            'reference_logo_count' => count($profile['logos'] ?? []),
            'evidence_sources' => $sources,
            ...($primary && count($primary) === $count - 1
                ? ['primary_facts_by_screen' => array_combine(range(2, $count), array_keys($primary))]
                : []),
        ];
    }

    public static function copyRule(string $language): string
    {
        $name = self::languageLabel($language);
        return "Mandatory language for all buyer-facing title, copy and fact_headlines fields: {$name}. "
            . 'Write those fields exclusively in that language even when the source or the draft is in another language. '
            . 'Localize generic words in the product name too. Before returning JSON, replace any remaining source-language text.';
    }

    public static function planDirections(array $profile, string $text): array
    {
        try {
            $validated = self::validateDirections($profile, $text);
            if (isset($validated['sections'])) {
                return $validated;
            }
        } catch (DetailError $error) {
            if (!in_array($error->errorCode, ['PLAN_INVALID', 'INPUT_INVALID'], true)) {
                throw $error;
            }
        }

        $creation = $profile['creation'];
        $primary = self::primaryEvidence($creation, self::evidenceSources($creation['selling_points']));
        if (count($primary) !== $creation['section_count'] - 1) {
            return $validated ?? throw $error;
        }

        // Recover only when there are enough distinct facts and each title can be checked before submission.
        $reply = DetailMarket::responseObject($text);
        $slots = ProjectAssets::orderedSlots($profile['assets']);
        $modules = $creation['modules'];
        $defaultModule = in_array('hero', $modules, true) ? 'hero' : $modules[0];
        $references = [];
        foreach ((array)($reply['panels'] ?? []) as $index => $panel) {
            if (!is_array($panel)) {
                continue;
            }
            $slot = $panel['product_reference'] ?? null;
            $id = $index === 0 ? 'cover' : ($panel['evidence_id'] ?? null);
            if (is_string($id) && is_int($slot) && isset($profile['assets'][$slot - 1])) {
                $references[$id] = ['slot' => $slot - 1, 'module' => $panel['module'] ?? null, 'title' => $panel['title'] ?? null];
            }
        }
        $sections = $seenTitles = [];
        foreach (['cover' => $creation['product_name']] + $primary as $id => $source) {
            $cover = $id === 'cover';
            $source = preg_replace('/\\s+/u', ' ', $source) ?? $source;
            $choice = $references[$id] ?? [];
            $module = $choice['module'] ?? null;
            $module = in_array($module, $modules, true) ? $module : $defaultModule;
            $options = $cover ? [$choice['title'] ?? null, $source] : [
                $reply['fact_headlines'][$id] ?? null, $choice['title'] ?? null,
            ];
            $title = self::recoveredTitle($source, $creation, $module, $options, $cover);
            $titleKey = self::copyKey($title);
            if (isset($seenTitles[$titleKey])) {
                throw new DetailError('PLAN_INVALID', '策划恢复后的分屏标题重复');
            }
            $seenTitles[$titleKey] = true;
            $label = mb_substr($title, 0, 28);
            $sections[] = [
                'key' => sprintf('s%02d', count($sections) + 1), 'composition' => $cover ? 'cover' : $module,
                'kind' => 'photo', 'label' => $label, 'title' => $title, 'body' => $title,
                'blocks' => [['module' => $module, 'label' => $label, 'copy' => []]],
                'photo' => ['file' => ProjectAssets::filename($choice['slot'] ?? $slots[0])],
                'style' => '保留真实商品配色与材质，重新设计整页统一的商业摄影和图文层级。',
                'direction' => $cover ? '以完整商品和商品名构成有辨识度的主视觉。'
                    : '选择能说明本屏标题的独立构图。结合特写、场景或由画面直接表达的事实设计，保持图文一体。',
            ];
        }
        return ['facts' => [], 'sections' => $sections];
    }

    private static function recoveredTitle(string $source, array $creation, string $module, array $options, bool $cover): string
    {
        if ($packTitle = self::englishPackTitle($source, $creation['language'])) {
            return $packTitle;
        }
        if (!$cover && self::languageScript($creation['language']) !== '\p{Latin}') {
            $options[] = $source;
        }
        $genericTitles = array_map(self::copyKey(...), DetailComposition::moduleLabels($creation['language']));
        foreach ($options as $option) {
            try {
                $title = DetailPlan::text($option, $cover ? 100 : 78);
                self::checkCopyNumbers($title, $creation['product_name'], $source, !$cover && $module === 'specification');
                self::checkCopyLanguage($title, $creation['language'], $cover && $title === $creation['product_name']);
                if ($cover || !in_array(self::copyKey($title), $genericTitles, true)) {
                    return $title;
                }
            } catch (DetailError) {
                // There may be another usable translation for this fact.
            }
        }
        throw new DetailError('PLAN_INVALID', '策划未返回符合所选语言的分屏文案');
    }

    public static function validateDirections(array $profile, string $text): array
    {
        $plan = DetailMarket::responseObject($text);
        $creation = $profile['creation'];
        $count = $creation['section_count'];
        $status = $plan['status'] ?? null;
        if ($status === 'insufficient') {
            $suggested = $plan['suggested_section_count'] ?? null;
            if (!is_int($suggested) || $suggested < 0 || $suggested >= $count) {
                throw new DetailError('PLAN_INVALID', '策划建议屏数无效');
            }
            return ['suggested_section_count' => $suggested];
        }

        $entries = $plan['panels'] ?? null;
        if ($status !== 'ready' || !is_array($entries) || !array_is_list($entries) || count($entries) !== $count) {
            throw new DetailError('PLAN_INVALID', '视觉策划需要按阅读顺序返回完整分屏');
        }
        $style = $plan['style'] ?? null;
        $style = DetailPlan::text(is_string($style) ? mb_substr(trim($style), 0, 240) : $style, 240);
        $modules = $creation['modules'];
        $genericTitles = array_map(self::copyKey(...), DetailComposition::moduleLabels($creation['language']));
        $sources = self::evidenceSources($creation['selling_points']);
        $sections = $seenFocus = $seenCopy = $seenEvidence = $seenObservations = [];

        foreach ($entries as $index => $panel) {
            if (!is_array($panel)) {
                throw new DetailError('PLAN_INVALID', '分屏策划格式无效');
            }
            $cover = $index === 0;
            // The first section always introduces the product, even when the model labels it as a benefit.
            $module = $cover ? 'cover' : ($panel['module'] ?? null);
            if (!$cover && !in_array($module, $modules, true)) {
                throw new DetailError('PLAN_INVALID', '视觉策划使用了未选中的分屏模块');
            }
            $reference = $panel['product_reference'] ?? null;
            if (!is_int($reference) || $reference < 1 || !isset($profile['assets'][$reference - 1])) {
                throw new DetailError('PLAN_INVALID', '策划使用了无效的商品参考图编号');
            }
            $evidence = $panel['evidence_id'] ?? '';
            if (!is_string($evidence) || ($evidence !== '' && !isset($sources[$evidence]))) {
                throw new DetailError('PLAN_INVALID', '策划引用了无效的商品资料');
            }
            $observation = !$cover && $evidence === '' ? ($panel['image_observation'] ?? '') : '';
            if (!$cover && $evidence === '') {
                if (!is_string($observation) || trim($observation) === '') {
                    throw new DetailError('PLAN_INVALID', '分屏须引用一条商家事实或一项商品图上的可见特征');
                }
                $observation = DetailPlan::text($observation, 72);
            }
            $observationKey = self::copyKey($observation);
            $focus = self::copyKey(DetailPlan::text($panel['focus'] ?? null, 96));
            $title = DetailPlan::text($panel['title'] ?? null, $cover ? 100 : 78);
            $copy = $panel['copy'] ?? '';
            $copy = $copy === '' ? '' : DetailPlan::text($copy, 100);
            $factText = $cover ? $creation['selling_points'] : ($sources[$evidence] ?? '');
            if (!$cover && ($packTitle = self::englishPackTitle($factText, $creation['language']))) {
                $title = $packTitle;
                $copy = '';
            }
            self::checkCopyLanguage($title, $creation['language'], $cover && $title === $creation['product_name']);
            if ($copy !== '') {
                self::checkCopyLanguage($copy, $creation['language']);
            }
            $direction = DetailPlan::text($panel['prompt'] ?? null, 480);
            $titleKey = self::copyKey($title);
            $copyKey = self::copyKey($copy);
            if (!$cover && ($titleKey === '' || in_array($titleKey, $genericTitles, true))) {
                throw new DetailError('PLAN_INVALID', '分屏标题须说明具体内容');
            }
            self::checkCopyNumbers($title . "\n" . $copy . "\n" . $observation, $creation['product_name'], $factText, $module === 'specification');
            if ($focus === '' || isset($seenFocus[$focus]) || isset($seenCopy[$titleKey])
                || ($copyKey !== '' && isset($seenCopy[$copyKey])) || (!$cover && isset($seenEvidence[$evidence]))
                || ($observation !== '' && ($observationKey === '' || isset($seenObservations[$observationKey])))) {
                continue;
            }
            $seenFocus[$focus] = true;
            $seenCopy[$titleKey] = true;
            if ($copyKey !== '') {
                $seenCopy[$copyKey] = true;
            }
            if (!$cover && $evidence !== '') {
                $seenEvidence[$evidence] = true;
            }
            if ($observationKey !== '') {
                $seenObservations[$observationKey] = true;
            }
            $label = mb_substr($title, 0, 28);
            $sections[] = [
                'key' => sprintf('s%02d', $index + 1),
                'composition' => $module, 'kind' => 'photo', 'label' => $label, 'title' => $title,
                'body' => $copy ?: $title,
                'blocks' => [['module' => $cover ? $modules[0] : $module, 'label' => $label, 'copy' => $copy === '' ? [] : [$copy]]],
                'photo' => ['file' => ProjectAssets::filename($reference - 1)],
                'style' => $style, 'direction' => $direction,
                ...$observation !== '' ? ['image_observation' => $observation] : [],
            ];
        }

        return count($sections) === $count
            ? ['facts' => [], 'sections' => $sections]
            : ['suggested_section_count' => count($sections)];
    }

    private static function evidenceSources(string $source): array
    {
        if (self::copyKey($source) === '') {
            return [];
        }
        // Split inline lists without breaking numbers such as 1,000 or dimension lists.
        $source = preg_replace('/(?<!\p{N})[,，]|[,，](?![ \t]*\p{N})|[|｜]|[ \t]+[-–—][ \t]+/u', '、', $source) ?? $source;
        // A spaced ampersand can join two feature phrases. Keep single-word pairs intact.
        $words = '[\p{L}\p{M}\p{N}-]+';
        $source = preg_replace("/({$words}[ \t]+{$words})[ \t]+&[ \t]+(?={$words}[ \t]+{$words})/u", '$1、', $source) ?? $source;
        return DetailMarket::evidenceSources($source);
    }

    private static function primaryEvidence(array $creation, array $sources): array
    {
        $count = $creation['section_count'] - 1;
        $product = self::copyKey($creation['product_name']);
        $sources = array_filter($sources, static fn(string $fact): bool => self::copyKey($fact) !== $product);
        $details = array_filter($sources, static fn(string $fact): bool => !str_contains(self::copyKey($fact), $product));
        return array_slice(count($details) >= $count ? $details : $sources, 0, $count, true);
    }

    private static function copyKey(string $copy): string
    {
        return mb_strtolower(preg_replace('/[^\p{L}\p{N}]+/u', '', $copy) ?? '');
    }

    private static function languageLabel(string $language): string
    {
        $name = match ($language) {
            'zh', 'zh-CN' => 'Simplified Chinese',
            'zh-Hant' => 'Traditional Chinese',
            'en' => 'English',
            'ja' => 'Japanese',
            'ko' => 'Korean',
            'es' => 'Spanish',
            'fr' => 'French',
            'de' => 'German',
            'pt' => 'Portuguese',
            'it' => 'Italian',
            'ru' => 'Russian',
            'ar' => 'Arabic',
            'hi' => 'Hindi',
            'th' => 'Thai',
            'vi' => 'Vietnamese',
            'id' => 'Indonesian',
            'ms' => 'Malay',
            'tr' => 'Turkish',
            default => $language,
        };
        return "{$name} ({$language})";
    }

    private static function languageScript(string $language): string
    {
        return match ($language) {
            'zh', 'zh-CN', 'zh-Hant' => '\p{Han}',
            'ja' => '\p{Han}\p{Hiragana}\p{Katakana}',
            'ko' => '\p{Hangul}',
            'ru' => '\p{Cyrillic}',
            'ar' => '\p{Arabic}',
            'hi' => '\p{Devanagari}',
            'th' => '\p{Thai}',
            default => '\p{Latin}',
        };
    }

    private static function checkCopyLanguage(string $copy, string $language, bool $brandOnly = false): void
    {
        $script = self::languageScript($language);
        if (preg_match('/[^\P{L}\p{Latin}' . $script . ']/u', $copy)
            || (!$brandOnly && !preg_match('/[' . $script . ']/u', $copy))) {
            throw new DetailError('PLAN_INVALID', '策划文案与所选语言不符');
        }
    }

    private static function normalizePackCount(string $text): string
    {
        return preg_replace_callback('/([一二两三四五六七八九十])(?=\s*件[套装])/u', static fn(array $match): string =>
            strtr($match[1], ['一' => '1', '二' => '2', '两' => '2', '三' => '3', '四' => '4', '五' => '5',
                '六' => '6', '七' => '7', '八' => '8', '九' => '9', '十' => '10']), mb_convert_kana($text, 'n')) ?? $text;
    }

    private static function englishPackTitle(string $source, string $language): ?string
    {
        if ($language === 'en' && preg_match('/\A([0-9]+)\s*(?:件[套装]|[- ]piece\s+set)\z/iu', self::normalizePackCount($source), $match)) {
            return $match[1] . '-Piece Set';
        }
        return null;
    }

    private static function checkCopyNumbers(string $copy, string $product, string $source, bool $specification): void
    {
        $numbers = static function (string $text): array {
            // Match the same explicitly supplied pack count in Chinese and translated copy.
            preg_match_all('/\p{N}+(?:[.,]\p{N}+)*/u', self::normalizePackCount($text), $matches);
            return $matches[0];
        };
        $visible = $numbers($copy);
        if (array_diff($visible, $numbers($product . "\n" . $source)) || ($specification && array_diff($numbers($source), $visible))) {
            throw new DetailError('PLAN_INVALID', '分屏文案中的数字须与商品资料一致');
        }
    }

    public static function submit(array $job, array $input, array $screen, callable $onCreated): int
    {
        $tenant = (int)$job['tenant_id'];
        $user = (int)$job['user_id'];
        $quote = $input['background_quote'];
        $params = $quote['params'] + ['batch_key' => 'detail-panel-' . $job['id'] . '-' . $screen['key']];
        $existing = AigcImageService::existingMarketSubmission($tenant, $user, $params, Projects::APP);
        if ($existing !== null) {
            return (int)$existing['task_id'];
        }
        $actual = self::quote($tenant, $quote['params']['ratio'], $quote['count']);
        if (!hash_equals(DetailMarket::identity($quote), DetailMarket::identity($actual))) {
            throw new DetailError('QUOTE_CHANGED', '分屏模型或报价已更新，请刷新报价后重新创作');
        }
        $slot = (int)substr($screen['photo']['file'], 8) - 1;
        $asset = $input['assets'][$slot] ?? null;
        if (!$asset) {
            throw new DetailError('ASSET_FORBIDDEN', '分屏缺少商品参考图');
        }
        $creation = $input['creation'];
        $params['reference_images'] = [$asset['uri']];
        $coverGuidance = ($screen['composition'] ?? '') === 'cover'
            ? '这一屏是商品首屏，完整展示参考图中的商品主体，再表达本屏主题。' : '';
        $sellerFact = $screen['seller_fact'] ?? null;
        $serverCopy = !empty($screen['server_copy']);
        $copyGuidance = $sellerFact === null
            ? '为本屏重新设计商品图与文字的整体版式。参考图仅用于保持商品外观，重新组织构图、光影和背景，不复用参考图的排版或文字。'
                . '采用清晰的字体、对比和信息层级，让商品和文字构成完整画面。四周留出安全边距，所有文字完整可读。'
                . '只绘制 authorized_visible_text 内的文案，按顺序用作标题和可选副标题，逐字准确，每条只出现一次。'
                . '可见文案必须为' . self::languageLabel($creation['language']) . '，保留原商品的真实品牌标志。不要翻译、改写或添加其他文字、数字、图标标签。'
            : '只根据 seller_fact 用指定的 language 绘制一句简短标题。忠实翻译或缩写商家原文，保留数字和单位，禁止补写未提供的规格或承诺。';
        $params['prompt'] = $quote['guidance']
            . "\n输出一张完整的电商详情页分屏，覆盖画面，不输出网页外框或多屏拼图。"
            . '保持参考商品的身份、结构、标志和颜色，产品为真实视觉主体。不得增加商品型号、认证、参数、功效或使用保证。'
            . $coverGuidance
            . ($serverCopy ? '只输出商品摄影和视觉画面，文案将在服务器排版。禁止添加文字、字母、数字、标签、徽章、图例、水印及配件列表。保留原商品本身的真实标识。此要求优先于下列创作方向。'
                : $copyGuidance . '禁止水印、额外品牌或装饰文字。')
            . "\n" . DetailPlan::encode([
                'target_market' => $creation['country'], 'platform' => $creation['target_platform'],
                'language' => $creation['language'], 'ratio' => $creation['aspect_ratio'],
                'consistent_style' => $screen['style'], 'visual_direction' => $screen['direction'],
                ...isset($screen['image_observation']) ? ['image_observation' => $screen['image_observation']] : [],
                ...$sellerFact !== null ? ['seller_fact' => $sellerFact] : ($serverCopy ? [] : [
                    'authorized_visible_text' => self::visibleCopy($screen),
                ]),
            ]);
        try {
            PointService::assertCanConsumeAmounts($tenant, $user, $quote['tenant_unit_points'], $quote['user_unit_points']);
        } catch (\RuntimeException $error) {
            throw new DetailError('INSUFFICIENT_POINTS', $error->getMessage());
        }
        $result = AigcImageService::generateMarketModelWithBillingOverride($tenant, $user, $params, [], Projects::APP, $onCreated);
        return (int)$result['task_id'];
    }

    private static function visibleCopy(array $screen): array
    {
        return array_values(array_unique([$screen['title'], ...array_merge(...array_column($screen['blocks'], 'copy'))]));
    }
}
