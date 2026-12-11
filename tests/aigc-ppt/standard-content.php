<?php

declare(strict_types=1);

require dirname(__DIR__, 2).'/vendor/autoload.php';

use app\common\service\app\aigc_ppt\{PptDeck, PptFigures, PptStandardCopy, PptStandardLayouts, PptStandardPrompts, PptWorkflow};

$evidence = '新门店试点。首批门店支持到店自提。已验证核销耗时 30 秒。';
$copy = PptStandardCopy::page([
    'subtitle'=>'本页详细介绍试点优势',
    'points'=>['首批门店支持到店自提。', '设备内置独立传感器。', '退款响应快两倍。', '小范围验证顾客取货体验。'],
    'blocks'=>[
        ['heading'=>'重点讲解功能', 'text'=>'描述门店如何组织动线。'],
        ['heading'=>'取货路径', 'body'=>'建议把等候区和交付区分开。'],
    ],
], $evidence);
if ($copy['subtitle'] !== '' || $copy['points'] !== ['首批门店支持到店自提。', '小范围验证顾客取货体验。']) {
    throw new RuntimeException('Audience copy and claim filtering failed');
}
if ($copy['blocks'] !== [['heading'=>'取货路径','text'=>'建议把等候区和交付区分开。']]
    || PptStandardCopy::line('已验证核销耗时 30 秒。', $evidence) === ''
    || PptStandardCopy::line('The device ships with an integrated thermal sensor.', 'Field trial proposal') !== ''
    || PptStandardCopy::line('Explain the service offering to the audience.', 'Field trial proposal') !== '') {
    throw new RuntimeException('Supported facts, instructions and unsourced specifications were not distinguished');
}
if (!PptStandardPrompts::noImages('社区活动策划', '整套不配图')
    || PptStandardPrompts::noImages('社区活动策划', '重点展示到访路线')) {
    throw new RuntimeException('Image opt-out did not preserve normal visual planning');
}

$template = PptWorkflow::TEMPLATES['report'];
$profiles = PptStandardLayouts::catalog($template, PptDeck::LAYOUTS, true);
if (count($profiles) !== 12) throw new RuntimeException('Upstream layout profiles are missing');
foreach ($profiles as $profile) {
    $layout = $profile['layout'];
    $outline = ['title'=>'门店试点', 'summary'=>'小范围验证顾客取货体验。', 'layout'=>$layout];
    $content = [
        'subtitle'=>'以客户动线验证流程',
        'blocks'=>[
            ['heading'=>'等候区', 'text'=>'建议明确队列与引导。'],
            ['heading'=>'交付区', 'text'=>'建议在短路径完成交付。'],
        ],
        'chart'=>[['label'=>'甲店','value'=>28], ['label'=>'乙店','value'=>30]],
        'rows'=>[['服务', '范围'], ['到店自提', '试点']],
    ];
    $slide = PptDeck::slide($outline, PptStandardLayouts::compose($outline, $content, $profile['id'], true));
    if (($slide['layout_id'] ?? '') !== $profile['id'] || ($layout !== 'cover' && empty($slide['scene']['blocks']))) {
        throw new RuntimeException('Layout did not retain editable geometry: '.$profile['id']);
    }
    if (count(PptFigures::plan([$slide], false)) !== (empty($profile['assets']) ? 0 : 1)) {
        throw new RuntimeException('Image slots and billable jobs differ: '.$profile['id']);
    }
}
echo "Standard audience copy, source claims, template geometry and asset slots passed\n";
