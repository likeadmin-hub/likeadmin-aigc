<?php

declare(strict_types=1);

require dirname(__DIR__, 2).'/vendor/autoload.php';

use app\common\service\app\aigc_ppt\{PptEditScope, PptSmartHtml, PptSmartHtmlAgent};

function expectSmartEdit(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

foreach (['给图片加说明', '请替换图片标题', 'Add an image caption', 'Replace the image with the uploaded photo', '不要更换图片'] as $instruction) {
    expectSmartEdit(!PptEditScope::requestsImage($instruction), 'Unexpected image intent: '.$instruction);
}
foreach (['请给选中的图片换一张', '给本页配图', '给封面加一张图片', 'Replace the current photo'] as $instruction) {
    expectSmartEdit(PptEditScope::requestsImage($instruction), 'Missing image intent: '.$instruction);
}

$settings = ['include_title'=>false, 'include_toc'=>false];
$html = static fn(string $title, string $body): string => '<section class="relative h-[720px] w-[1280px] overflow-hidden" data-slide-title="'.$title.'"><h2>'.$title.'</h2>'.$body.'</section>';
$cover = $html('城市更新', '<p>滨水公共空间</p>');
$image = '<img data-ppt-image="old" data-ppt-prompt="滨水公园" alt="原图">';
$inner = $html('滨水设计', $image);
$slides = [PptSmartHtml::slide($cover, 0, $settings), PptSmartHtml::slide($inner, 1, $settings)];
$slides[1]['figures'][0]['asset'] = ['uri'=>'uploads/old.png'];
$read = static fn(int $page): array => ['getSlideAtIndex', ['index'=>$page,'includeFullContent'=>true]];
$save = static fn(int $page, string $body): array => ['saveSlide', ['index'=>$page, 'replaceOldSlideAtIndex'=>true, 'html'=>$body]];
$generate = ['generateAssets', ['assets'=>[['kind'=>'image','prompt'=>'开放的滨水公园']]]];

function replaySmartEdit(array $slides, array $settings, string $message, string $target, bool $images, array $actions,
    string $source = '滨水公共空间'): array
{
    $index = 0;
    return PptSmartHtmlAgent::run(
        ['id'=>1, 'tenant_id'=>1, 'user_id'=>1, 'model'=>'fixture', 'title'=>'城市更新', 'source'=>$source, 'file_name'=>'原始资料.txt'],
        $settings + ['agent_request'=>['page'=>1,'target'=>$target,'message'=>$message,'image_model'=>'fixture-image']],
        $slides, 8, static function (array $params) use ($images, $actions, &$index): array {
            expectSmartEdit(in_array('generateAssets', array_column(array_column($params['tools'], 'function'), 'name'), true) === $images,
                'Actual marketplace tool catalog does not match this turn’s image permission');
            $round = $index++;
            $calls = $actions[$round] ?? [];
            if (is_callable($calls)) {
                $calls = $calls(array_values(array_filter($params['messages'], static fn(array $message): bool => $message['role'] === 'tool')), $params);
            }
            if (isset($calls['raw'])) return $calls['raw'];
            if (!$calls) return ['content'=>'已完成'];
            return ['tool_calls'=>array_map(static fn(array $call, int $i): array => [
                'id'=>"$round-$i", 'function'=>['name'=>$call[0], 'arguments'=>$call[1]],
            ], $calls, array_keys($calls))];
        }
    );
}

$result = replaySmartEdit($slides, $settings, '修改当前页标题', '', false, [[$read(1)], [$save(1, $html('滨水步道', $image))]]);
expectSmartEdit($result['changed'] && $result['slides'][0] === $slides[0] && $result['image_job'] === null
    && $result['slides'][1]['figures'][0]['asset'] === $slides[1]['figures'][0]['asset'], 'Text edits lost the existing image or leaked image work');

$result = replaySmartEdit($slides, $settings, '修改当前页标题', '', false, [
    [$read(0), $read(1)], [$save(1, $html('滨水步道', $image)), $save(0, $html('越界修改', '')), $generate],
]);
expectSmartEdit(!$result['changed'] && $result['slides'] === $slides && $result['image_job'] === null, 'Unauthorized mutation was applied');

$result = replaySmartEdit($slides, $settings, '请更换图片', 'html:1', true, [
    [$read(1), $generate],
    static function (array $responses) use ($save, $html): array {
        $asset = json_decode($responses[1]['content'], true, flags: JSON_THROW_ON_ERROR)['result']['assets'][0];
        return [$save(1, $html('滨水设计', '<img src="'.$asset['url'].'" alt="新图">'))];
    },
]);
expectSmartEdit($result['changed'] && $result['image_job']['reference_page'] === 1 && $result['image_job']['reference_figure'] === 'old'
    && $result['slides'][0] === $slides[0], 'The pending replacement did not preserve the approved scope and asset reference');

$editedHeading = str_replace('<h2>滨水设计</h2>', '<h2>滨水步道</h2>', $inner);
$emptyHintRead = '{"index":0,"includeFullContent":true,"elementPath":"","componentId":"","elementOffset":0,"elementLimit":30}';
$readCover = ['id'=>'read-cover','type'=>'function','function'=>['name'=>'getSlideAtIndex','arguments'=>$emptyHintRead]];
$nativeRead = ['type'=>'function_call','call_id'=>'read-cover','name'=>'getSlideAtIndex','arguments'=>$emptyHintRead];
$result = replaySmartEdit($slides, $settings, '只改选中的标题', 'html:0', false, [
    ['raw'=>['tool_calls'=>[$readCover], '_responses_output'=>[$nativeRead]]],
    static function (array $responses, array $params) use ($cover, $read, $save, $editedHeading): array {
        $exchange = $params['messages'][1];
        $raw = json_decode($responses[0]['content'], true, flags: JSON_THROW_ON_ERROR);
        expectSmartEdit(($raw['result']['slide']['html'] ?? null) === $cover, 'Blank Smart hints prevented full slide discovery');
        $arguments = $exchange['tool_calls'][0]['function']['arguments'];
        expectSmartEdit(json_decode($arguments, true, flags: JSON_THROW_ON_ERROR) === [
            'index'=>0, 'includeFullContent'=>true, 'elementPath'=>null, 'componentId'=>null, 'elementOffset'=>0, 'elementLimit'=>30,
        ] && $exchange['_responses_output'][0]['arguments'] === $arguments, 'The tool history did not replay the canonical hints');
        return [$read(1), $save(1, $editedHeading)];
    },
]);
expectSmartEdit($result['changed'] && $result['slides'][0] === $slides[0]
    && $result['slides'][1]['html'] === $editedHeading && $result['slides'][1]['figures'] === $slides[1]['figures'],
    'Empty discovery hints prevented the scoped text edit or changed its existing image');

$result = replaySmartEdit($slides, $settings, '只改选中的标题', 'html:0', false, [
    [['readSourceDocuments', ['query'=>null, 'maxChars'=>5000]]],
    [$read(1)],
    static function (array $responses, array $params) use ($save, $inner, $editedHeading): array {
        $history = json_encode($params['messages'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        expectSmartEdit(str_contains($history, 'Earlier tool results') && !str_contains($history, 'SMART_OLD_SOURCE_MARKER'),
            'Old Smart source tool results were replayed in full');
        $raw = json_decode($responses[0]['content'] ?? '{}', true, flags: JSON_THROW_ON_ERROR)['result']['slide'] ?? [];
        expectSmartEdit(count($responses) === 1 && $raw['index'] === 1 && $raw['html'] === $inner,
            'Compaction did not keep the current complete Smart HTML');
        expectSmartEdit(str_contains($params['content'], 'Current slide index: 1.')
            && str_contains($params['content'], '<h2>滨水设计</h2>'),
            'Compaction lost the currently selected Smart element');
        return [$save(1, $editedHeading)];
    },
], 'SMART_OLD_SOURCE_MARKER'.str_repeat('这是原始公共空间记录。', 150));
expectSmartEdit($result['changed'] && $result['slides'][0] === $slides[0] && $result['image_job'] === null
    && $result['slides'][1]['html'] === $editedHeading
    && $result['slides'][1]['figures'] === $slides[1]['figures'],
    'Compacted Smart history changed content outside the selected element or lost its existing image');

$validSave = ['id'=>'valid-save', 'type'=>'function', 'function'=>[
    'name'=>'saveSlide', 'arguments'=>['index'=>1, 'replaceOldSlideAtIndex'=>true, 'html'=>$editedHeading],
]];
foreach ([
    ['tool_calls'=>[$validSave, ['id'=>'bad', 'function'=>[
        'name'=>'saveSlide', 'arguments'=>'{"index":',
    ]]]],
    ['tool_calls'=>[$validSave, ['id'=>'bad', 'function'=>[
        'name'=>'saveSlide', 'arguments'=>['index'=>1, 'replaceOldSlideAtIndex'=>true],
    ]]]],
    ['tool_calls'=>[$validSave, ['id'=>'bad', 'function'=>[
        'name'=>'getSlideAtIndex', 'arguments'=>['index'=>1,'includeFullContent'=>true,'elementPath'=>'','componentId'=>'','elementLimit'=>0],
    ]]]],
    ['finish_reason'=>'max_output_tokens', 'tool_calls'=>[$validSave]],
] as $invalid) {
    $result = replaySmartEdit($slides, $settings, '只改选中的标题', 'html:0', false, [
        [$read(1)], ['raw'=>$invalid],
    ]);
    expectSmartEdit(!$result['changed'] && $result['slides'] === $slides && $result['image_job'] === null
        && $result['tools'] === ['getSlideAtIndex'],
        'An incomplete Smart batch executed a tool before validation');
}

$extra = PptSmartHtml::slide($html('设计流程','<p>项目安排</p>'),2,$settings);
$deck = [...$slides,$extra];
$remove = ['deleteSlide',['index'=>2]];
$result = replaySmartEdit($deck, $settings, '删除第3页', 'page', false, [[$read(2)],[$remove]]);
expectSmartEdit($result['changed'] && $result['slides']===$slides, 'Default visible page blocked an explicit different slide.');
foreach ([['不要删除第3页','page'],['删除第3页','html:0'],['删除第3页的配图','page'],['删除第1页','page']] as [$message,$target]) {
    $reply=replaySmartEdit($deck,$settings,$message,$target,false,[[$read(2)],[$remove]]);
    expectSmartEdit(!$reply['changed'] && $reply['slides']===$deck,'Deletion escaped the requested scope.');
}
echo "Smart editor scoped changes, context compaction, atomic validation and image receipts passed\n";
