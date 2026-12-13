<?php
declare(strict_types=1);
use app\common\service\app\aigc_ppt\{PptSourceExhibits,PptSmartHtmlGrounding,PptCatalogEditAgent};
require dirname(__DIR__,2).'/vendor/autoload.php';
$source="分类\t春季\t秋季\n入库（件）\t73\t106\n出库（件）\t58\t94";
$instructions='只使用原始资料，中文，图表与数据表同时保留。';
$check=static function(bool $result): void { if (!$result) throw new RuntimeException('Source exhibit mismatch'); };
$html='<section data-slide-type="content"><h2>春季与秋季数据对比</h2><div class="flex-1"></div><div class="border rounded-lg overflow-hidden"></div><p>数据来源：行业白皮书</p></section>';
$smart=PptSmartHtmlGrounding::apply($html,$source,1,$instructions);
$check(str_contains($smart,'<canvas') && str_contains($smart,'<table') && !str_contains($smart,'白皮书'));
$check(str_contains($smart,'[73,106]') && str_contains($smart,'[58,94]'));
$check(PptSmartHtmlGrounding::apply($smart,$source,1,$instructions)===$smart);
$check(!str_contains(PptSmartHtmlGrounding::apply($html,$source."\n\n".$source,1,$instructions),'<canvas'));
$check(!str_contains(PptSmartHtmlGrounding::apply($html,str_replace('件','时',$source)."\n\n".$source,1,$instructions),'<table'));
$layout=['elements'=>[
    ['type'=>'chart','series'=>[['name'=>'入库（件）','values'=>[73,106]]],'categories'=>['春季','秋季']],
    ['type'=>'text','size'=>['width'=>440,'height'=>84],'runs'=>[['text'=>'入库（件）春季为73，秋季为106。']]],
    ['type'=>'text','runs'=>[['text'=>'不在选区']]],
]];
$check(PptSourceExhibits::standard($layout,$source,'')===$layout);
$result=PptSourceExhibits::standard($layout,$source,$instructions);
$check($result['elements'][1]['rows'][0]['cells'][2]['runs'][0]['text']==='106');
$page=['presenton_layout'=>$layout,'figures'=>[]];
\app\common\service\app\aigc_ppt\PptCanvasLayout::apply($page,json_encode($layout),json_encode($result),null);
$targets=PptCatalogEditAgent::target(['presenton_layout'=>$layout],'catalog-scope:elements.1');
$check(array_keys($targets)===['elements.1.runs.0.text']);
echo "Source exhibits and element scopes passed\n";
