<?php

declare(strict_types=1);

require dirname(__DIR__, 2).'/vendor/autoload.php';

use app\common\service\app\aigc_ppt\{PptDeck, PptStandardEditAgent, PptStandardLayouts};

function expectStandardAgent(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function replayStandardAgent(array $slides, string $message, array $rounds, array $request = [], ?string $source = null): array
{
    $project = ['id'=>42, 'tenant_id'=>1, 'user_id'=>1, 'title'=>'滨水更新', 'theme'=>'minimal',
        'source'=>$source ?? '河道步行调查，单位米。东段：步道20，绿道15。西段：步道35，绿道30。', 'model'=>'fixture'];
    $options = ['agent_request'=>$request + ['message'=>$message, 'page'=>1, 'target'=>'', 'image_model'=>'']];
    $round = 0;
    return PptStandardEditAgent::run($project, $options, $slides, 12, static function (array $params) use (&$round, $rounds): array {
        $turn = $round++;
        $step = $rounds[$turn] ?? [];
        expectStandardAgent($params['action_code'] === 'ppt_edit_agent' && $params['model_selection'] === 'fixture',
            'The replay did not use the marketplace editor contract');
        if (is_callable($step)) {
            $responses = [];
            foreach ($params['messages'] as $message) {
                if ($message['role'] === 'tool') $responses[] = json_decode($message['content'], true, 16, JSON_THROW_ON_ERROR);
            }
            $step = $step($responses, $params);
        }
        if (isset($step['raw'])) return $step['raw'];
        if (!$step) return ['content'=>'已完成修改。'];
        $calls = [];
        foreach ($step as $index=>[$name, $arguments]) {
            $calls[] = ['id'=>"$turn-$index", 'type'=>'function', 'function'=>[
                'name'=>$name, 'arguments'=>json_encode((object)$arguments, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ]];
        }
        return ['tool_calls'=>$calls];
    });
}

function standardAgentSlide(string $layoutId, array $content): array
{
    $profile = PptStandardLayouts::find($layoutId);
    $outline = PptDeck::outlinePage($content + ['layout'=>$profile['layout']]);
    $content = PptStandardLayouts::compose($outline, $content, $layoutId, (bool)$profile['assets']);
    return PptDeck::slide($outline, $content);
}

$read = static fn(int $index): array => ['getSlideAtIndex', ['index'=>$index, 'includeFullContent'=>true]];
$schema = static fn(string $layout): array => ['getContentSchemaFromLayoutId', ['layoutId'=>$layout]];
$reflow = static fn(int $index, string $layout, array $content): array => ['updateSlide', [
    'index'=>$index, 'layoutId'=>$layout, 'content'=>json_encode($content, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
]];
$edit = static fn(int $index, string $path, string $text): array => ['updateElement', ['index'=>$index, 'elementPath'=>$path, 'text'=>$text]];
$prepare = ['generateAssets', ['assets'=>[['kind'=>'image', 'prompt'=>'滨水步道概念插画，侧光，画面无文字']]]];

$receipt = ['uri'=>'upload/ppt/river.png', 'storage_scope'=>'tenant', 'storage_engine'=>'local', 'storage_domain'=>''];
$caption = '滨水步行轴概念图';
$copy = ['title'=>'滨水步行轴', 'blocks'=>[['heading'=>'连续步道', 'text'=>'串联河道两侧入口。']]];
$imagePage = standardAgentSlide('visual-right', $copy + [
    'subtitle'=>'从东段入口沿水岸步行', 'eyebrow'=>'步行优先', 'notes'=>'关于连续步道的讲稿',
    'image_brief'=>'东段入口、木栈道和绿化岸线', 'image_caption'=>$caption, 'frame'=>'rail',
]) + ['asset'=>$receipt, 'asset_key'=>'existing-photo-key', 'summary'=>'审阅过的滨水步行轴大纲'];
$chartCopy = [
    'title'=>'步行空间调查', 'blocks'=>[['heading'=>'河道两段', 'text'=>'对比沿岸步道与绿道。']],
    'chart'=>[['label'=>'东段', 'value'=>20], ['label'=>'西段', 'value'=>35]],
];
$chart = standardAgentSlide('evidence-chart', $chartCopy + [
    'chart_type'=>'line','series'=>[['name'=>'步道', 'values'=>[20,35]], ['name'=>'绿道', 'values'=>[15,30]]],
    'unit'=>'米', 'source_label'=>'河道步行调查', 'notes'=>'调查依据',
]) + ['summary'=>'审阅过的步行空间大纲'];
$cover = standardAgentSlide('cover-text', ['title'=>'滨水更新', 'subtitle'=>'连接城区与河道']);
$end = standardAgentSlide('closing-focus', ['title'=>'下一阶段', 'blocks'=>[['heading'=>'实地调查', 'text'=>'沿河核查连接点。']]]);
$slides = [$cover, $imagePage, $chart, $end];

$result = replayStandardAgent($slides, '把第2、3页重新排版，保持全部文案和数据，第二页把图挪到左侧。', [
    [['getAvailableLayouts', []], $schema('visual-left'), $schema('evidence-chart'), $read(1), $read(2)],
    [$reflow(1, 'visual-left', $copy), $reflow(2, 'evidence-chart', $chartCopy)],
]);
expectStandardAgent($result['changed'] && $result['image_job'] === null, 'Reflow should not queue a new image');
[$newCover, $newImage, $newChart, $newEnd] = $result['slides'];
expectStandardAgent($newCover === $cover && $newEnd === $end, 'Multi-page reflow changed unrelated slides');
expectStandardAgent($newImage['layout_id'] === 'visual-left' && $newImage['scene']['visuals'][0]['col'] === 0
    && $newImage['scene']['visuals'][0]['caption'] === $caption, 'The selected reflow did not move the existing image');
foreach (['asset', 'asset_key', 'notes', 'summary', 'eyebrow', 'image_brief', 'frame', 'subtitle'] as $field) {
    expectStandardAgent($newImage[$field] === $imagePage[$field], 'Reflow lost '.$field);
}
foreach (['chart', 'chart_type', 'series', 'unit', 'source_label', 'notes', 'summary'] as $field) {
    expectStandardAgent($newChart[$field] === $chart[$field], 'Reflow changed chart evidence '.$field);
}

$result = replayStandardAgent($slides, '请给选中的图片换一张。', [
    [$read(1), $prepare],
    static function (array $responses) use ($edit): array {
        $pending = $responses[1]['result']['assets'][0];
        expectStandardAgent($pending['status'] === 'pending' && str_starts_with($pending['url'], 'ppt-asset://'),
            'Image preparation did not return an opaque pending receipt');
        return [$edit(1, 'image', $pending['url'])];
    },
], ['target'=>'image', 'image_model'=>'fixture-image']);
expectStandardAgent($result['changed'] && $result['image_job'] === ['page'=>1, 'figure'=>'', 'prompt'=>$prepare[1]['assets'][0]['prompt']]
    && $result['slides'] === $slides && $result['message'] === '配图任务已提交',
    'A pending replacement should leave the existing receipt and content intact until generation succeeds');

$result = replayStandardAgent($slides, '请给选中的图片换一张。', [
    [$read(1), $prepare],
    [$read(1)],
    static function (array $responses, array $params) use ($edit): array {
        expectStandardAgent(count($responses) === 1 && $responses[0]['result']['index'] === 1,
            'The latest authoritative page read was dropped during compaction');
        foreach ($params['messages'] as $message) {
            if ($message['role'] === 'assistant' && preg_match('~"pendingImage":"(ppt-asset://[a-z0-9_-]+)"~',
                $message['content'] ?? '', $handle)) return [$edit(1, 'image', $handle[1])];
        }
        throw new RuntimeException('Compaction lost the same-turn pending image handle');
    },
], ['target'=>'image', 'image_model'=>'fixture-image']);
expectStandardAgent($result['changed'] && $result['image_job']['page'] === 1 && $result['slides'] === $slides,
    'An intervening read invalidated the original photo or its pending replacement');

foreach ([
    ['统一标题文字。', [[$read(1), $read(2)], [$edit(1, 'title', '连续水岸'), $edit(2, 'title', '越界修改')]], []],
    ['修改第2和第三页的标题。', [[$read(1), $read(2)], [$edit(1, 'title', '连续水岸'), $edit(2, 'title', '')]], []],
    ['统一所有页面标题，保持第2页不变。', [[$read(0), $read(1)], [$edit(0, 'title', '河道更新'), $edit(1, 'title', '越界修改')]], []],
    ['请更换图片并修改本页标题。', [[$read(1), $prepare], [$edit(1, 'title', '连续水岸')]], ['image_model'=>'fixture-image']],
    ['请更换图片并修改本页标题。', [[$read(1), $prepare], [$edit(1, 'title', '连续水岸'), $edit(1, 'image', 'https://images.invalid/stale')]], ['image_model'=>'fixture-image']],
    ['把本页改成无图样式。', [[['getAvailableLayouts', []], $schema('feature-cards'), $read(1)], [$reflow(1, 'feature-cards', $copy)]], []],
] as [$instruction, $rounds, $request]) {
    $result = replayStandardAgent($slides, $instruction, $rounds, $request);
    expectStandardAgent(!$result['changed'] && $result['slides'] === $slides && $result['image_job'] === null,
        'An incomplete or out-of-scope edit was applied: '.$instruction);
}

$result = replayStandardAgent($slides, '修改第2到第4页的标题。', [
    [$read(1), $read(2), $read(3)],
    [$edit(1, 'title', '连续水岸'), $edit(2, 'title', '沿岸空间'), $edit(3, 'title', '水岸接续')],
]);
expectStandardAgent($result['changed'] && array_column($result['slides'], 'title') === ['滨水更新','连续水岸','沿岸空间','水岸接续'],
    'Explicit multi-page edit did not update the whole requested range');

$result = replayStandardAgent($slides, '删除第2页并修改第4页的标题。', [
    [$read(1)],
    [['deleteSlide', ['index'=>1]]],
    [$read(2), $edit(2, 'title', '后续调查')],
]);
expectStandardAgent($result['changed'] && array_column($result['slides'], 'title') === ['滨水更新','步行空间调查','后续调查'],
    'Slide order changes did not retain the original authorized page identity');

$result = replayStandardAgent($slides, '调整当前页标题。', []);
expectStandardAgent(!$result['changed'] && $result['message'] === '本轮未修改演示文稿。',
    'The model claimed a change without executing a tool');

$newBlock = ['heading'=>'保留码头', 'text'=>'用原有平台连接步道。'];
$insert = ['addElement', ['index'=>1, 'insertIndex'=>1, 'element'=>json_encode(
    ['type'=>'textBlock'] + $newBlock, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR
)]];
$result = replayStandardAgent($slides, '在本页添加一张说明卡片。', [
    [$read(1), ['getAvailableBlocks', ['index'=>1]]],
    static function (array $responses) use ($insert): array {
        expectStandardAgent($responses[1]['result']['currentBlocks'] === 1 && $responses[1]['result']['maxBlocks'] === 3,
            'The native block discovery did not inspect the current template layout');
        return [$insert];
    },
]);
$edited = $result['slides'];
$block = $edited[1]['scene']['blocks'][1];
expectStandardAgent($result['changed'] && $block['heading'] === $newBlock['heading'] && $block['text'] === $newBlock['text']
    && $edited[1]['scene']['blocks'][0]['id'] === $slides[1]['scene']['blocks'][0]['id']
    && $edited[1]['scene']['visuals'] === $slides[1]['scene']['visuals'] && $edited[1]['asset'] === $receipt
    && $edited[2] === $slides[2], 'Adding a block did not preserve the existing text, image or neighbouring page');

$result = replayStandardAgent($edited, '删除选中的卡片。', [
    [$read(1)],
    [['deleteElement', ['index'=>1, 'elementPath'=>'blocks.'.$block['id'].'.heading']]],
], ['target'=>'block:'.$block['id']]);
expectStandardAgent($result['changed'] && $result['slides'] === $slides, 'Deleting the selected block did not restore the original layout');

$result = replayStandardAgent($slides, '改一下标题。', [[$read(1)], [$insert]], ['target'=>'title']);
expectStandardAgent(!$result['changed'] && $result['slides'] === $slides, 'Selected title scope allowed a block insertion');

$oldSource = 'LARGE_OLD_SOURCE_MUST_NOT_REPLAY'.str_repeat('岸线调查资料。', 300);
$selectedTitle = '把选中标题改成连续水岸。';
$compacted = replayStandardAgent($slides, $selectedTitle, [
    [['readSourceDocuments', ['maxChars'=>5000]], ['getTemplateSummary', []]],
    [$read(1)],
    static function (array $responses, array $params) use ($edit, $imagePage, $selectedTitle): array {
        $history = json_encode($params['messages'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        expectStandardAgent(str_contains($history, 'Earlier tool results') && !str_contains($history, 'LARGE_OLD_SOURCE_MUST_NOT_REPLAY'),
            'Old source and tool results were replayed in full');
        $raw = $responses[0]['result'] ?? [];
        expectStandardAgent(count($responses) === 1 && $raw['index'] === 1 && $raw['title'] === $imagePage['title']
            && in_array('title', array_column($raw['elements'], 'elementPath'), true),
            'Compaction lost the authoritative current page or left orphan tool responses');
        expectStandardAgent(str_contains($history, $selectedTitle) && str_contains($params['system_prompt'], 'scope may change: title'),
            'Compaction lost the current request or selected element');
        return [$edit(1, 'title', '连续水岸')];
    },
], ['target'=>'title'], $oldSource);
$expected = $slides;
$expected[1]['title'] = '连续水岸';
expectStandardAgent($compacted['changed'] && $compacted['slides'] === $expected && $compacted['image_job'] === null,
    'Compacted history allowed edits outside the selected title or touched the existing image');

$call = static fn(string $id, string $name, string $arguments): array =>
    ['id'=>$id, 'type'=>'function', 'function'=>['name'=>$name, 'arguments'=>$arguments]];
$valid = $call('valid-edit', 'updateElement', '{"index":1,"elementPath":"title","text":"连续水岸"}');
foreach ([
    ['tool_calls'=>[$valid, $call('bad-json','updateElement','{"index":')]],
    ['tool_calls'=>[$valid, $call('missing-field','updateElement','{"index":1}')]],
    ['tool_calls'=>[$valid, $call('json-list','getTemplateSummary','[]')]],
    ['tool_calls'=>[$valid, $call('unknown-tool','unknownTool','{}')]],
    ['tool_calls'=>[$valid, $call('','getTemplateSummary','{}')]],
    ['tool_calls'=>[$valid, $call('valid-edit','getTemplateSummary','{}')]],
    ['finish_reason'=>'length', 'tool_calls'=>[$valid]],
    ['finish_reason'=>'incomplete', 'tool_calls'=>[$valid]],
    ['usage'=>['completion_tokens'=>PHP_INT_MAX], 'tool_calls'=>[$valid]],
] as $invalid) {
    $result = replayStandardAgent($slides, $selectedTitle, [[$read(1)], ['raw'=>$invalid]], ['target'=>'title']);
    expectStandardAgent(!$result['changed'] && $result['slides'] === $slides && $result['image_job'] === null
        && $result['tools'] === ['getSlideAtIndex'],
        'An incomplete or malformed batch executed a tool before validation');
}

$result = replayStandardAgent($slides, $selectedTitle, [
    [$read(1)], [$edit(1, 'title', '连续水岸')], ['raw'=>['finish_reason'=>'length', 'content'=>'未完成']],
], ['target'=>'title']);
expectStandardAgent(!$result['changed'] && $result['slides'] === $slides && $result['image_job'] === null,
    'A truncated terminal reply saved an earlier staged edit');

$result = replayStandardAgent($slides, $selectedTitle, [
    [$read(1)], [$edit(1, 'title', '连续水岸')], [['getTemplateSummary', []]],
    [['getTemplateSummary', []]], [['getTemplateSummary', []]],
], ['target'=>'title']);
expectStandardAgent(!$result['changed'] && $result['slides'] === $slides && $result['image_job'] === null,
    'Exhausting tool rounds without a terminal reply saved a staged edit');

echo "Standard agent reflow, scoped edits, context compaction and atomic tool validation passed\n";
