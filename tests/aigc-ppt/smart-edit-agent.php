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

function replaySmartEdit(array $slides, array $settings, string $message, string $target, bool $images, array $actions): array
{
    $index = 0;
    return PptSmartHtmlAgent::run(
        ['id'=>1, 'tenant_id'=>1, 'user_id'=>1, 'model'=>'fixture', 'title'=>'城市更新', 'source'=>'滨水公共空间'],
        $settings + ['agent_request'=>['page'=>1,'target'=>$target,'message'=>$message,'image_model'=>'fixture-image']],
        $slides, 8, static function (array $params) use ($images, $actions, &$index): array {
            expectSmartEdit(in_array('generateAssets', array_column(array_column($params['tools'], 'function'), 'name'), true) === $images,
                'Actual marketplace tool catalog does not match this turn’s image permission');
            $round = $index++;
            $calls = $actions[$round] ?? [];
            if (is_callable($calls)) $calls = $calls(array_values(array_filter($params['messages'], static fn(array $message): bool => $message['role'] === 'tool')));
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

echo "Smart editor image intent, marketplace tools, edit scope and pending receipt passed\n";
