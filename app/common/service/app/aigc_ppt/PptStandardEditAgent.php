<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

use app\common\service\power\MarketTextModelRuntimeService;
use InvalidArgumentException;

/** Translates Presenton's Standard tool calls to the persisted native slide representation. */
final class PptStandardEditAgent
{
    private const MAX_ROUNDS = 5;
    private const MAX_TOOL_CALLS = 20;
    private const TEXT_LIMITS = ['title'=>100, 'subtitle'=>84, 'eyebrow'=>45];

    private array $read = [];
    private array $layoutSchemas = [];
    private bool $readLayouts = false;
    private ?array $asset = null;
    private ?array $imageJob = null;
    private array $originalIndices;
    private readonly array $editableIndices;

    private function __construct(
        private readonly array $project,
        private readonly array $options,
        private array $slides,
        private readonly int $limit,
        private readonly array $request,
    ) {
        $this->originalIndices = array_keys($slides);
        $this->editableIndices = $request['target'] === ''
            ? PptEditScope::requestedPages($slides, $request['message'], $request['page']) : [$request['page']];
    }

    public static function target(array $slide, string $target): void
    {
        if ($target === '' || $target === 'page') return;
        foreach (self::elements($slide) as $element) {
            if ($element['scope'] === $target) return;
        }
        throw new InvalidArgumentException('所选元素已变化，请重新选择');
    }

    public static function run(array $project, array $options, array $slides, int $limit, ?callable $generate = null): array
    {
        $request = $options['agent_request'];
        self::target($slides[$request['page']], $request['target']);
        $agent = new self($project, $options, $slides, $limit, $request);
        $model = $generate === null
            ? MarketTextModelRuntimeService::resolveAgentModel((int)$project['tenant_id'], $project['model']) : [];
        $generate ??= static fn(array $params): array => MarketTextModelRuntimeService::generate(
            (int)$project['tenant_id'], (int)$project['user_id'], $params
        );
        return $agent->execute($generate, $model);
    }

    private function execute(callable $generate, array $model): array
    {
        $original = $this->slides;
        $userText = $this->request['message'];
        $system = file_get_contents(__DIR__.'/presenton/standard-agent.txt');
        $assetAllowed = $this->allowsImage();
        $system .= "\nSelected slide index: ".$this->request['page'].". Deck page limit: ".$this->limit.". ";
        $system .= match ($this->request['target']) {
            '' => 'Editable original slide indices: '.json_encode($this->editableIndices).'. Use the latest request to choose the relevant slides within that scope.',
            'page' => 'Only the selected slide may change.',
            default => 'Only the element in this selected scope may change: '.$this->request['target'].'.',
        };
        if (!in_array($this->request['target'], ['', 'page'], true)) {
            $selection = array_filter(self::elements($original[$this->request['page']]),
                fn(array $element): bool => $element['scope'] === $this->request['target']);
            $system .= "\nSelection at the start of this turn (reference data; inspect before writing): "
                .json_encode(array_values($selection), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }
        $system .= $assetAllowed
            ? "\nOne requested marketplace image may be queued. Inspect the target first. Generate an asset with generateAssets, then pass its returned pending URL unchanged as updateElement.text for that image element."
            : "\nImage generation is unavailable for this turn. Do not suggest it has occurred.";
        $tools = self::tools($assetAllowed);
        $messages = [];
        foreach (array_slice($this->options['agent_turns'] ?? [], -4) as $turn) {
            $messages[] = ['role'=>'user', 'content'=>$turn['user']];
            $messages[] = ['role'=>'assistant', 'content'=>$turn['assistant']];
        }
        $messages[] = ['role'=>'user', 'content'=>$userText];
        $executed = [];
        $reply = '';
        $mutations = ['updateElement', 'addElement', 'deleteElement', 'addNewSlideLayout', 'updateSlide', 'deleteSlide', 'generateAssets'];
        $failedMutations = [];
        $callCount = 0;
        $finished = false;
        for ($round = 0; $round < self::MAX_ROUNDS; $round++) {
            $prepared = PptAgentContext::prepare($messages, $system, $tools, $model);
            $remaining = self::MAX_TOOL_CALLS - $callCount;
            $result = $generate($prepared + [
                'content'=>$userText, 'system_prompt'=>$system, 'tools'=>$tools, 'tool_choice'=>$remaining ? 'auto' : 'none',
                '_agent_tool_history'=>true, '_strict_output_budget'=>true, '_disable_model_fallback'=>true, '_disable_transient_retry'=>true,
                '_disable_compatibility_retry'=>true, 'model_selection'=>$this->project['model'],
                'source_app_code'=>PptStudio::CODE, 'app_code'=>PptStudio::CODE, 'business_table'=>PptStudio::TABLE,
                'business_id'=>(int)$this->project['id'], 'action_code'=>'ppt_edit_agent',
            ]);
            $batch = PptAgentContext::calls($result, $tools, $remaining, $prepared['max_tokens']);
            if ($batch === null) break;
            if (!$batch) {
                $finished = true;
                $reply = PptDeck::text($result['content'] ?? '', 800);
                break;
            }
            $callCount += count($batch);
            $assistant = ['role'=>'assistant', 'content'=>(string)($result['content'] ?? ''), 'tool_calls'=>array_column($batch, 0)];
            if (!empty($result['_responses_output'])) $assistant['_responses_output'] = $result['_responses_output'];
            $messages[] = $assistant;
            foreach ($batch as [$call, $args]) {
                $name = $call['function']['name'];
                $mutation = in_array($name, $mutations, true) ? json_encode([
                    $name, $args['index'] ?? null, $args['elementPath'] ?? null,
                ]) : '';
                try {
                    $value = $this->dispatch($name, $args);
                    $answer = ['ok'=>true, 'tool'=>$name, 'result'=>$value];
                    $executed[] = $name;
                    if ($mutation !== '') unset($failedMutations[$mutation]);
                } catch (InvalidArgumentException $error) {
                    $answer = ['ok'=>false, 'tool'=>$name, 'error'=>$error->getMessage()];
                    if ($mutation !== '') $failedMutations[$mutation] = true;
                }
                $messages[] = [
                    'role'=>'tool', 'tool_call_id'=>(string)$call['id'],
                    'content'=>json_encode($answer, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                ];
            }
        }
        if (!$finished || $failedMutations || ($this->asset !== null && $this->imageJob === null)) {
            return ['changed'=>false, 'slides'=>$original, 'tools'=>$executed, 'message'=>'未能完成本轮修改，原稿已保留。', 'image_job'=>null];
        }
        $changed = $original !== $this->slides || $this->imageJob !== null;
        if ($this->imageJob !== null) $reply = '配图任务已提交';
        elseif (!$changed && (array_intersect($executed, $mutations) || preg_match('/^(?:已|完成|done\b|updated\b)/iu', $reply))) {
            $reply = '本轮未修改演示文稿。';
        }
        return [
            'changed'=>$changed, 'slides'=>$this->slides, 'tools'=>$executed,
            'message'=>$reply ?: ($changed ? '修改已应用' : '本轮未修改演示文稿。'), 'image_job'=>$this->imageJob,
        ];
    }

    private function dispatch(string $name, array $args): array
    {
        return match ($name) {
            'getTemplateSummary' => $this->summary(),
            'getAvailableLayouts' => $this->readLayouts(),
            'getAvailableBlocks' => $this->readBlocks($args),
            'getContentSchemaFromLayoutId' => $this->contentSchema($args),
            'searchSlide' => $this->search($args),
            'readSourceDocuments' => $this->source($args),
            'getSlideAtIndex' => $this->readSlide($args),
            'updateElement' => $this->updateElement($args),
            'addElement' => $this->addElement($args),
            'deleteElement' => $this->deleteElement($args),
            'addNewSlideLayout' => $this->saveSlide($args, false),
            'updateSlide' => $this->saveSlide($args, true),
            'deleteSlide' => $this->deleteSlide($args),
            'generateAssets' => $this->generateAsset($args),
            default => throw new InvalidArgumentException('请选择可用的工具'),
        };
    }

    private function summary(): array
    {
        return [
            'title'=>$this->project['title'], 'template'=>$this->options['template']['name'] ?? '',
            'theme'=>$this->options['template']['palette'] ?? PptDeck::theme($this->project['theme']),
            'slideCount'=>count($this->slides), 'selectedIndex'=>$this->request['page'],
            'slides'=>array_map(static fn(int $index, array $slide): array =>
                ['index'=>$index, 'title'=>$slide['title'], 'layoutId'=>$slide['layout_id'] ?? $slide['layout']],
                array_keys($this->slides), $this->slides),
        ];
    }

    private function catalog(): array
    {
        $template = $this->options['template'] ?? [];
        $layouts = $template['layouts'] ?? PptDeck::LAYOUTS;
        if (($this->options['include_title'] ?? true) && !in_array('cover', $layouts, true)) $layouts[] = 'cover';
        $hasAssets = (bool)array_filter(array_column($this->slides, 'asset'));
        $profiles = PptStandardLayouts::catalog($template, $layouts, $this->allowsImage() || $hasAssets);
        // Multi-figure slides are editable by stable figure path. Their body does
        // not use the scene block representation accepted by a whole-page edit.
        return array_column(array_filter($profiles, static fn(array $profile): bool => count($profile['assets']) <= 1), null, 'id');
    }

    private function readLayouts(): array
    {
        $this->readLayouts = true;
        return ['layouts'=>array_values(array_map(static fn(array $profile): array =>
            ['layoutId'=>$profile['id'], 'description'=>$profile['description'], 'slots'=>$profile['slots'],
                'assets'=>$profile['assets']], $this->catalog()))];
    }

    private function readBlocks(array $args): array
    {
        $index = $this->index($args['index'] ?? null);
        $slide = $this->slides[$index];
        $profile = self::blockLayout($slide);
        $count = count($slide['scene']['blocks']);
        $min = array_sum(array_column($profile['slots'], 'min'));
        $max = array_sum(array_column($profile['slots'], 'max'));
        return [
            'index'=>$index, 'layoutId'=>$profile['id'], 'blockType'=>'textBlock',
            'minBlocks'=>$min, 'maxBlocks'=>$max, 'currentBlocks'=>$count,
            'nextCapacity'=>$count < $max ? PptStandardLayouts::blockCapacity($profile, $count + 1) : [],
        ];
    }

    private static function blockLayout(array $slide): array
    {
        $profile = PptStandardLayouts::find($slide['layout_id'] ?? '');
        if (!$profile || empty($slide['scene']['blocks']) || empty($profile['slots']) || !empty($slide['figures'])) {
            throw new InvalidArgumentException('当前页没有可增删的原生文字区块');
        }
        return $profile;
    }

    private function addElement(array $args): array
    {
        $index = $this->index($args['index'] ?? null);
        $this->assertScope($index);
        $slide = $this->slides[$index];
        $profile = self::blockLayout($slide);
        if (!preg_match('/(?:新增|增加|添加|插入|加上|补充|補充|补上|補上|再写|再寫)|\b(?:add|append|insert)\b/iu', $this->request['message'])) {
            throw new InvalidArgumentException('只有明确要求新增文字区块时才可插入');
        }
        if (array_diff_key(self::elements($slide), $this->read[$index] ?? [])) {
            throw new InvalidArgumentException('请先完整读取该页');
        }
        $element = is_string($args['element'] ?? null) ? json_decode($args['element'], true, 6) : null;
        if (!is_array($element) || ($element['type'] ?? null) !== 'textBlock' || array_diff(array_keys($element), ['type','heading','text'])) {
            throw new InvalidArgumentException('请提供包含标题和正文的原生文字区块');
        }
        $blocks = $slide['scene']['blocks'];
        $position = $args['insertIndex'] ?? count($blocks);
        if (!is_int($position) || $position < 0 || $position > count($blocks)) throw new InvalidArgumentException('区块位置超出范围');
        $id = 'edit-'.bin2hex(random_bytes(6));
        array_splice($blocks, $position, 0, [[
            'id'=>$id, 'heading'=>self::text($element['heading'] ?? null, 48, true),
            'text'=>self::text($element['text'] ?? null, 120),
        ]]);
        $this->reflowBlocks($index, $profile, $blocks);
        return ['added'=>true, 'index'=>$index, 'elementPath'=>'blocks.'.$id.'.heading'];
    }

    private function deleteElement(array $args): array
    {
        $index = $this->index($args['index'] ?? null);
        $slide = $this->slides[$index];
        $path = $args['elementPath'] ?? null;
        if (!is_string($path) || !preg_match('/^blocks\.([a-z][a-z0-9_-]{0,31})\.(?:heading|text)$/D', $path, $match)
            || empty($this->read[$index][$path])) throw new InvalidArgumentException('请先读取要删除的文字区块');
        $this->assertScope($index, 'block:'.$match[1]);
        if (!preg_match('/(?:删除|刪除|移除|去掉|拿掉|删掉|刪掉)|\b(?:delete|remove|drop)\b/iu', $this->request['message'])) {
            throw new InvalidArgumentException('只有明确要求删除文字区块时才可移除');
        }
        $profile = self::blockLayout($slide);
        $blocks = array_values(array_filter($slide['scene']['blocks'], static fn(array $block): bool => $block['id'] !== $match[1]));
        if (count($blocks) === count($slide['scene']['blocks'])) throw new InvalidArgumentException('找不到该文字区块');
        $this->reflowBlocks($index, $profile, $blocks);
        return ['deleted'=>true, 'index'=>$index, 'elementPath'=>$path];
    }

    private function reflowBlocks(int $index, array $profile, array $blocks): void
    {
        $count = count($blocks);
        if ($count < array_sum(array_column($profile['slots'], 'min')) || $count > array_sum(array_column($profile['slots'], 'max'))) {
            throw new InvalidArgumentException('当前版式的区块数量已达上限或下限');
        }
        $slide = $this->slides[$index];
        $content = array_replace($slide, ['blocks'=>$blocks]);
        foreach ($slide['scene']['visuals'] ?? [] as $visual) {
            if ($visual['type'] === 'image' && isset($visual['caption'])) $content['image_caption'] = $visual['caption'];
        }
        $composed = PptStandardLayouts::compose($slide, $content, $profile['id'], (bool)$profile['assets']);
        $scene = $composed['scene'] ?? [];
        if (count($scene['blocks'] ?? []) !== $count) throw new InvalidArgumentException('当前版式没有足够的区块位置');
        $capacity = PptStandardLayouts::blockCapacity($profile, $count);
        foreach ($scene['blocks'] as $i=>&$block) {
            $limit = $capacity[$i];
            if ($block['heading'] !== $blocks[$i]['heading'] || $block['text'] !== $blocks[$i]['text']
                || mb_strlen($block['heading']) > $limit['heading_chars'] || mb_strlen($block['text']) > $limit['body_chars']
                || mb_strwidth($block['heading']) > $limit['heading_width'] || mb_strwidth($block['text']) > $limit['body_width']) {
                throw new InvalidArgumentException('区块超出版面容量，请精简新增文案或选择另一版式');
            }
            $block['id'] = $blocks[$i]['id'];
            $block['style'] = $blocks[$i]['style'] ?? $block['style'];
        }
        unset($block);
        $scene = PptScene::normalize($scene);
        if (($scene['visuals'] ?? []) !== ($slide['scene']['visuals'] ?? [])) {
            throw new InvalidArgumentException('保留当前页的图表、表格及图片位置时，无法增删文字区块');
        }
        if (!PptScene::fitsLayout($scene, $slide['layout'])) throw new InvalidArgumentException('当前版式无法容纳修改后的区块');
        $this->slides[$index]['scene'] = $scene;
        unset($this->read[$index]);
    }

    private function contentSchema(array $args): array
    {
        $id = $args['layoutId'] ?? null;
        $profile = is_string($id) ? ($this->catalog()[$id] ?? null) : null;
        if (!$profile) throw new InvalidArgumentException('请选择当前模板提供的版式');
        $this->layoutSchemas[$id] = true;
        $layout = $profile['layout'];
        $properties = [
            'title'=>['type'=>'string', 'maxLength'=>100], 'subtitle'=>['type'=>'string', 'maxLength'=>84],
        ];
        if ($layout !== 'cover') {
            $properties['blocks'] = ['type'=>'array', 'minItems'=>1, 'maxItems'=>array_sum(array_column($profile['slots'], 'max')),
                'items'=>['type'=>'object', 'properties'=>[
                    'heading'=>['type'=>'string', 'maxLength'=>48], 'text'=>['type'=>'string', 'maxLength'=>120],
                ], 'required'=>['heading','text'], 'additionalProperties'=>false]];
        }
        if (!empty($profile['assets'])) $properties['image_caption'] = ['type'=>'string', 'maxLength'=>42];
        if ($layout === 'table') {
            $properties['rows'] = ['type'=>'array', 'minItems'=>2, 'maxItems'=>5,
                'items'=>['type'=>'array', 'maxItems'=>4, 'items'=>['type'=>'string', 'maxLength'=>30]]];
        }
        if ($layout === 'chart') {
            $properties['chart'] = ['type'=>'array', 'minItems'=>2, 'maxItems'=>8, 'items'=>['type'=>'object',
                'properties'=>['label'=>['type'=>'string','maxLength'=>21], 'value'=>['type'=>'number']],
                'required'=>['label','value']]];
            $properties['chart_type'] = ['type'=>'string','enum'=>['bar','line']];
        }
        $required = $layout === 'cover' ? ['title','subtitle'] : ['title','blocks'];
        if ($layout === 'table') $required[] = 'rows';
        if ($layout === 'chart') $required[] = 'chart';
        return ['layoutId'=>$id, 'contentSchema'=>[
            'type'=>'object', 'properties'=>$properties, 'required'=>$required, 'additionalProperties'=>false,
        ]];
    }

    private function source(array $args): array
    {
        $source = (string)$this->project['source'];
        $query = PptDeck::text($args['query'] ?? '', 1000);
        $match = $query !== '' ? mb_stripos($source, $query) : false;
        $max = min(30000, max(1000, (int)($args['maxChars'] ?? 8000)));
        return [
            'found'=>$source !== '', 'name'=>$this->project['file_name'] ?? '', 'queryMatched'=>$match !== false,
            'text'=>mb_substr($source, $match === false ? 0 : max(0, $match-500), $max),
        ];
    }

    private function search(array $args): array
    {
        $query = PptDeck::text($args['query'] ?? '', 1000, true);
        $limit = min(10, max(1, (int)($args['limit'] ?? 5)));
        $results = [];
        foreach ($this->slides as $index=>$slide) {
            $parts = [];
            foreach (self::elements($slide) as $element) {
                if ($element['type'] !== 'image') $parts[] = $element['value'];
            }
            $text = json_encode($parts, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $hit = mb_stripos($text, $query);
            if ($hit === false) continue;
            $results[] = ['index'=>$index, 'title'=>$slide['title'], 'snippet'=>mb_substr($text, max(0, $hit-60), 180)];
            if (count($results) >= $limit) break;
        }
        return ['count'=>count($results), 'results'=>$results];
    }

    private static function elements(array $slide): array
    {
        $elements = [];
        foreach (self::TEXT_LIMITS as $key=>$limit) {
            $scope = $key === 'eyebrow' ? 'page' : $key;
            $elements[$key] = ['elementPath'=>$key, 'type'=>'text', 'scope'=>$scope, 'value'=>$slide[$key] ?? ''];
        }
        if (!empty($slide['points']) && empty($slide['scene']['blocks']) && empty($slide['figures']) && $slide['layout'] !== 'cover') {
            $elements['points'] = ['elementPath'=>'points', 'type'=>'text-list', 'scope'=>'page', 'value'=>$slide['points']];
        }
        foreach ($slide['scene']['blocks'] ?? [] as $block) {
            foreach (['heading', 'text'] as $field) {
                $path = 'blocks.'.$block['id'].'.'.$field;
                $elements[$path] = ['elementPath'=>$path, 'componentId'=>$block['id'], 'type'=>'text',
                    'scope'=>'block:'.$block['id'], 'value'=>$block[$field]];
            }
        }
        foreach ($slide['figures'] ?? [] as $figure) {
            foreach (['heading', 'text', 'image'] as $field) {
                $path = 'figures.'.$figure['id'].'.'.$field;
                $elements[$path] = ['elementPath'=>$path, 'componentId'=>$figure['id'], 'type'=>$field === 'image' ? 'image' : 'text',
                    'scope'=>'figure:'.$figure['id'], 'value'=>$field === 'image' ? !empty($figure['asset']) : $figure[$field]];
            }
        }
        $scene = $slide['scene'] ?? [];
        $imageSlot = in_array('image', array_column($scene['visuals'] ?? [], 'type'), true);
        $canPlaceImage = in_array($slide['layout'], ['cover','list','compare','timeline'], true)
            && empty($scene['visuals']) && count($scene['blocks'] ?? []) <= 3;
        if (empty($slide['figures']) && ($imageSlot || $canPlaceImage || !empty($slide['asset']))) {
            $elements['image'] = ['elementPath'=>'image', 'type'=>'image', 'scope'=>'image', 'value'=>!empty($slide['asset'])];
        }
        if ($slide['layout'] === 'table' && !empty($slide['rows'])) {
            $elements['rows'] = ['elementPath'=>'rows', 'type'=>'table', 'scope'=>'page', 'value'=>$slide['rows']];
        }
        if ($slide['layout'] === 'chart' && !empty($slide['chart'])) {
            $elements['chart'] = ['elementPath'=>'chart', 'type'=>'chart', 'scope'=>'page', 'value'=>[
                'chartType'=>$slide['chart_type'], 'categories'=>array_column($slide['chart'], 'label'),
                'series'=>($slide['series'] ?? []) ?: [['name'=>$slide['title'], 'values'=>array_column($slide['chart'], 'value')]],
            ]];
        }
        return $elements;
    }

    private function readSlide(array $args): array
    {
        $index = $this->index($args['index'] ?? null);
        $elements = self::elements($this->slides[$index]);
        $path = $args['elementPath'] ?? null;
        $component = $args['componentId'] ?? null;
        if ($path !== null && $component !== null) throw new InvalidArgumentException('请选择单个元素或区块');
        if ($path !== null) {
            if (!is_string($path) || !isset($elements[$path])) throw new InvalidArgumentException('找不到该元素，请重新读取页面');
            $elements = [$elements[$path]];
        } elseif ($component !== null) {
            $elements = array_filter($elements, static fn(array $element): bool => ($element['componentId'] ?? null) === $component);
            if (!$elements) throw new InvalidArgumentException('找不到该区块，请重新读取页面');
        } elseif (empty($args['includeFullContent'])) {
            $elements = array_slice(array_values($elements), max(0, (int)($args['elementOffset'] ?? 0)), min(50, max(1, (int)($args['elementLimit'] ?? 30))));
        }
        foreach ($elements as $element) $this->read[$index][$element['elementPath']] = true;
        return ['index'=>$index, 'title'=>$this->slides[$index]['title'], 'layoutId'=>$this->slides[$index]['layout_id'] ?? $this->slides[$index]['layout'],
            'elements'=>array_values($elements)];
    }

    private function index(mixed $index, bool $insertion = false): int
    {
        if (!is_int($index) || $index < 0 || $index >= count($this->slides) + (int)$insertion) {
            throw new InvalidArgumentException('页面编号超出范围，请使用从零开始的页索引');
        }
        return $index;
    }

    private function inScope(int $index, ?string $scope): bool
    {
        $original = $this->originalIndices[$index];
        $target = $this->request['target'];
        if ($target === '') return $original === null || in_array($original, $this->editableIndices, true);
        return $original === $this->request['page'] && ($target === 'page' || $scope === $target);
    }

    private function assertScope(int $index, ?string $scope = null): void
    {
        if (!$this->inScope($index, $scope)) {
            throw new InvalidArgumentException('修改超出所选范围');
        }
    }

    private function updateElement(array $args): array
    {
        $index = $this->index($args['index'] ?? null);
        $path = $args['elementPath'] ?? null;
        $slide = $this->slides[$index];
        $elements = self::elements($slide);
        if (!is_string($path) || !isset($elements[$path], $this->read[$index][$path])) {
            throw new InvalidArgumentException('请先读取目标元素，并使用返回的 elementPath');
        }
        $element = $elements[$path];
        $this->assertScope($index, $element['scope']);
        $field = match ($element['type']) {
            'table'=>'tableCell', 'text-list'=>'items', 'chart'=>'chart', default=>'text',
        };
        $patch = array_diff_key($args, array_flip(['index', 'elementPath', $field]));
        if (array_filter($patch, static fn(mixed $value): bool => $value !== null)) {
            throw new InvalidArgumentException('当前元素只能使用对应的内容字段修改');
        }
        if ($element['type'] === 'image') return $this->assignImage($index, $path, $args['text'] ?? null);
        if ($element['type'] === 'text') $slide = self::updateText($slide, $path, $args['text'] ?? null);
        elseif ($element['type'] === 'text-list') $slide['points'] = self::points($args['items'] ?? null);
        elseif ($element['type'] === 'table') $slide = self::updateCell($slide, $args['tableCell'] ?? null);
        elseif ($element['type'] === 'chart') $slide = $this->updateChart($slide, $args['chart'] ?? null);
        $changed = $this->slides[$index] !== $slide;
        $this->slides[$index] = $slide;
        return ['updated'=>$changed, 'index'=>$index, 'elementPath'=>$path];
    }

    private static function updateText(array $slide, string $path, mixed $text): array
    {
        if (isset(self::TEXT_LIMITS[$path])) {
            $slide[$path] = self::text($text, self::TEXT_LIMITS[$path], $path === 'title');
            return $slide;
        }
        [$type, $id, $field] = explode('.', $path);
        if ($type === 'blocks') {
            $blocks = &$slide['scene']['blocks'];
            foreach ($blocks as &$block) {
                if ($block['id'] !== $id) continue;
                $value = self::text($text, $field === 'heading' ? 48 : 240, $field === 'heading');
                if (mb_strwidth($value) > ($field === 'heading' ? $block['w']*10 : $block['w']*$block['h']*7)) {
                    throw new InvalidArgumentException('区块文字超过版面容量，请精简文字');
                }
                $block[$field] = $value;
                break;
            }
            unset($block, $blocks);
        } elseif ($type === 'figures') {
            foreach ($slide['figures'] as &$figure) {
                if ($figure['id'] !== $id) continue;
                $figure[$field] = self::text($text, $field === 'heading' ? 40 : 100, $field === 'heading');
                break;
            }
            unset($figure);
        }
        return $slide;
    }

    private static function updateCell(array $slide, mixed $cell): array
    {
        if (!is_array($cell) || !in_array($cell['section'] ?? null, ['columns','rows'], true)) {
            throw new InvalidArgumentException('请指定要修改的表格单元格');
        }
        $column = $cell['columnIndex'] ?? null;
        $bodyRow = $cell['rowIndex'] ?? null;
        $row = $cell['section'] === 'columns' ? 0 : (is_int($bodyRow) && $bodyRow >= 0 ? $bodyRow+1 : -1);
        if (!is_int($column) || !isset($slide['rows'][$row][$column])) throw new InvalidArgumentException('表格单元格不存在');
        $slide['rows'][$row][$column] = self::text($cell['text'] ?? null, 30, true);
        return $slide;
    }

    private function updateChart(array $slide, mixed $chart): array
    {
        if (!is_array($chart) || array_diff(array_keys($chart), ['chartType','categories','series'])) {
            throw new InvalidArgumentException('请提供可编辑的图表数据或类型');
        }
        $type = $chart['chartType'] ?? $slide['chart_type'];
        if (!in_array($type, ['bar','line'], true)) throw new InvalidArgumentException('当前图表支持柱状图和折线图');
        $categories = $chart['categories'] ?? array_column($slide['chart'], 'label');
        $series = $chart['series'] ?? (($slide['series'] ?? []) ?: [['name'=>$slide['title'], 'values'=>array_column($slide['chart'], 'value')]]);
        if (!is_array($categories) || !array_is_list($categories) || count($categories) < 2 || count($categories) > 8
            || !is_array($series) || !array_is_list($series) || !$series || count($series) > 3) {
            throw new InvalidArgumentException('图表需要 2 至 8 个类别和 1 至 3 组数据');
        }
        $labels = array_map(static fn(mixed $label): string => self::text($label, 21, true), $categories);
        if (count(array_unique($labels)) !== count($labels)) throw new InvalidArgumentException('图表类别不能重复');
        $groups = [];
        foreach ($series as $group) {
            $values = $group['values'] ?? null;
            if (!is_array($values) || !array_is_list($values) || count($values) !== count($labels)) {
                throw new InvalidArgumentException('每组数据的数量必须与类别一致');
            }
            foreach ($values as $value) {
                if ((!is_float($value) && !is_int($value)) || !is_finite((float)$value)) throw new InvalidArgumentException('图表值必须是可用数字');
            }
            $groups[] = ['name'=>self::text($group['name'] ?? '', 40), 'values'=>array_map('floatval', $values)];
        }
        $evidence = $this->evidence()."\n".json_encode([$slide['chart'], $slide['series']], JSON_THROW_ON_ERROR);
        $updated = array_replace($slide, [
            'chart_type'=>$type, 'chart'=>array_map(static fn(string $label, float $value): array => compact('label','value'), $labels, $groups[0]['values']),
            'series'=>$groups,
        ]);
        if (isset($chart['categories']) || isset($chart['series'])) PptDeck::checkChartEvidence($updated, $evidence);
        return $updated;
    }

    private function evidence(): string
    {
        return (string)$this->project['source']."\n".(string)($this->options['instructions'] ?? '')."\n".$this->request['message'];
    }

    private function saveSlide(array $args, bool $replace): array
    {
        if ($this->imageJob) throw new InvalidArgumentException('请先完成当前配图');
        if (!$replace && $this->request['target'] !== '') throw new InvalidArgumentException('请先取消当前选区');
        if (!$replace && count($this->slides) >= min($this->limit, PptDeck::MAX_PAGES)) {
            throw new InvalidArgumentException('页数已达上限');
        }
        $id = $args['layoutId'] ?? null;
        if (!$this->readLayouts || !is_string($id) || empty($this->layoutSchemas[$id])) throw new InvalidArgumentException('请先读取当前模板的版式及内容字段');
        $profile = $this->catalog()[$id];
        $layout = $profile['layout'];
        $index = $this->index($args['index'] ?? null, !$replace);
        $previous = $replace ? $this->slides[$index] : [];
        if ($replace) {
            $this->assertScope($index);
            if (array_diff_key(self::elements($previous), $this->read[$index] ?? [])) {
                throw new InvalidArgumentException('请先完整读取该页');
            }
            if (!empty($previous['figures']) || (!empty($previous['asset']) && !$profile['assets'])
                || (in_array($previous['layout'], ['chart','table'], true) && $previous['layout'] !== $layout)
                || (($previous['layout'] === 'cover') !== ($layout === 'cover'))) {
                throw new InvalidArgumentException('此版式无法保留当前页的图片、图表或页面类型');
            }
        } elseif (($index === 0 && $this->slides[0]['layout'] === 'cover') || ($index > 0 && $layout === 'cover')) {
            throw new InvalidArgumentException('请在封面后添加普通页面');
        }
        $raw = $args['content'] ?? null;
        if (!is_string($raw) || strlen($raw) > 8000) throw new InvalidArgumentException('请提供符合版式的 JSON 字符串');
        $content = json_decode($raw, true, 20);
        $schema = $this->contentSchema(['layoutId'=>$id])['contentSchema'];
        if (!is_array($content) || array_is_list($content)
            || array_diff(array_keys($content), array_keys($schema['properties']))
            || array_diff($schema['required'], array_keys($content))) {
            throw new InvalidArgumentException('请为所选版式填写完整内容');
        }
        $content['title'] = self::text($content['title'], 100, true);
        if (array_key_exists('subtitle', $content)) $content['subtitle'] = self::text($content['subtitle'], 84, $layout === 'cover');
        if ($layout !== 'cover') {
            $blocks = $content['blocks'] ?? null;
            if (!is_array($blocks) || !array_is_list($blocks) || !$blocks
                || count($blocks) > $schema['properties']['blocks']['maxItems']) {
                throw new InvalidArgumentException('请按版式提供完整的文字区块');
            }
            foreach ($blocks as $i=>$block) {
                if (!is_array($block) || array_diff(array_keys($block), ['heading','text'])) throw new InvalidArgumentException('区块内容格式无效');
                $content['blocks'][$i] = [
                    'heading'=>self::text($block['heading'] ?? null, 48, true),
                    'text'=>self::text($block['text'] ?? null, 120),
                ];
            }
        }
        if ($replace) {
            $content += array_intersect_key($previous, array_flip([
                'subtitle', 'chart_type', 'unit', 'source_label', 'eyebrow', 'image_brief', 'metrics', 'frame',
            ]));
            foreach ($previous['scene']['visuals'] ?? [] as $visual) {
                if ($visual['type'] === 'image' && isset($visual['caption'])) {
                    $content['image_caption'] ??= $visual['caption'];
                    break;
                }
            }
        }
        $content['frame'] ??= $this->options['template']['frame'] ?? 'classic';
        $outline = PptDeck::outlinePage(['layout'=>$layout] + $content);
        $content = PptStandardLayouts::compose($outline, $content, $id, (bool)$profile['assets']);
        $slide = PptDeck::slide($outline, $content);
        if ($slide['layout'] !== $layout) throw new InvalidArgumentException('版式缺少符合要求的实际数据');
        if (isset($content['blocks']) && $content['blocks'] !== array_map(
            static fn(array $block): array => ['heading'=>$block['heading'], 'text'=>$block['text']],
            $slide['scene']['blocks'] ?? []
        )) {
            throw new InvalidArgumentException('当前版式无法容纳完整区块内容，请选择另一版式或调整文案长度');
        }
        if (!empty($previous['series'])) {
            if ($slide['chart'] !== $previous['chart']) {
                throw new InvalidArgumentException('请先用 updateElement 修改多系列图表的数据，再重排页面');
            }
            $slide['series'] = $previous['series'];
        }
        PptDeck::checkChartEvidence($slide, $this->evidence()."\n".json_encode(
            [$previous['chart'] ?? [], $previous['series'] ?? []], JSON_THROW_ON_ERROR
        ));
        if ($replace) {
            $this->slides[$index] = array_replace($slide, array_intersect_key($previous, array_flip(['asset','asset_key','notes','summary'])));
            unset($this->read[$index]);
        } else {
            array_splice($this->slides, $index, 0, [$slide]);
            array_splice($this->originalIndices, $index, 0, [null]);
            $this->read = [];
        }
        return [($replace ? 'updated' : 'added')=>true, 'index'=>$index, 'layoutId'=>$id];
    }

    private function deleteSlide(array $args): array
    {
        $index = $this->index($args['index'] ?? null);
        if ($this->request['target'] !== '' || $this->imageJob || !isset($this->read[$index])) {
            throw new InvalidArgumentException('删除前请读取页面，并取消选区或完成当前配图');
        }
        $instruction = $this->request['message'];
        $whole = '(?:这|這|该|該|当|當|整|当前|目前|第\s*[一二三四五六七八九十百零兩两\d\s、,，和及与到至第-]+)?[页頁]';
        if (!preg_match('/(?:删除|刪除|移除|去掉|拿掉|删掉|刪掉)\s*(?:整张?|整張?)?'.$whole.'(?!的|上|里|裡|中)|\b(?:delete|remove|drop)\s+(?:the\s+|this\s+|current\s+)?(?:entire\s+)?slides?\b(?!\s+(?:title|image|text|content))/iu', $instruction)) {
            throw new InvalidArgumentException('只有明确要求删除页面时才可删除');
        }
        $this->assertScope($index);
        if (count($this->slides) <= 2) throw new InvalidArgumentException('演示文稿至少保留两页');
        array_splice($this->slides, $index, 1);
        array_splice($this->originalIndices, $index, 1);
        $this->read = [];
        return ['deleted'=>true, 'index'=>$index];
    }

    private function allowsImage(): bool
    {
        $target = $this->request['target'];
        if ($target !== '' && $target !== 'page' && $target !== 'image' && !str_starts_with($target, 'figure:')) return false;
        return !empty($this->request['image_model']) && PptEditScope::requestsImage($this->request['message'], $target === 'image');
    }

    private function generateAsset(array $args): array
    {
        $items = $args['assets'] ?? null;
        if ($this->asset || !is_array($items) || !array_is_list($items) || count($items) !== 1
            || ($items[0]['kind'] ?? null) !== 'image') {
            throw new InvalidArgumentException('请先读取目标页面；本轮可准备一张图片');
        }
        $this->assertInspectedImage();
        $prompt = self::text($items[0]['prompt'] ?? null, 400, true);
        $this->asset = ['url'=>'ppt-asset://'.bin2hex(random_bytes(12)), 'prompt'=>$prompt];
        return ['assets'=>[['kind'=>'image', 'url'=>$this->asset['url'], 'status'=>'pending']]];
    }

    private function assertInspectedImage(): void
    {
        foreach ($this->read as $index=>$paths) {
            foreach (array_intersect_key(self::elements($this->slides[$index]), $paths) as $element) {
                if ($element['type'] === 'image' && $this->inScope($index, $element['scope'])) return;
            }
        }
        throw new InvalidArgumentException('请先读取所选范围内的图片位置');
    }

    private function assignImage(int $index, string $path, mixed $value): array
    {
        if (!$this->asset || $this->imageJob || !is_string($value) || $value !== $this->asset['url']) {
            throw new InvalidArgumentException('请使用本轮生成的图片凭据');
        }
        $figure = $path === 'image' ? '' : explode('.', $path)[1];
        $this->imageJob = ['page'=>$index, 'figure'=>$figure, 'prompt'=>$this->asset['prompt']];
        return ['updated'=>true, 'index'=>$index, 'elementPath'=>$path, 'imageStatus'=>'pending'];
    }

    private static function points(mixed $items): array
    {
        if (!is_array($items) || !array_is_list($items) || !$items || count($items) > 4) {
            throw new InvalidArgumentException('请提供 1 至 4 条有效要点');
        }
        return array_map(static fn(mixed $item): string => self::text($item, 100, true), $items);
    }

    private static function text(mixed $value, int $max, bool $required = false): string
    {
        if (!is_string($value) || mb_strlen(trim($value)) > $max) {
            throw new InvalidArgumentException("请提供不超过 {$max} 字的文本");
        }
        return PptDeck::text($value, $max, $required);
    }

    private static function tools(bool $image): array
    {
        $tools = json_decode(file_get_contents(__DIR__.'/presenton/standard-agent-tools.json'), true, 40, JSON_THROW_ON_ERROR);
        return $image ? $tools : array_values(array_filter($tools, static fn(array $tool): bool =>
            $tool['function']['name'] !== 'generateAssets'));
    }
}
