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
$panels=str_replace(['class="flex-1"','class="border rounded-lg overflow-hidden"'],
    ['class="flex-1 relative items-center"','class="flex-1 border rounded-lg overflow-hidden flex flex-col"'],$html);
$both=PptSmartHtmlGrounding::apply($panels,$source,1,$instructions);
$check(substr_count($both,'<canvas')===1 && substr_count($both,'<table')===1);
$ambiguous=str_replace('border rounded-lg overflow-hidden','relative justify-center',$panels);
$check(!str_contains(PptSmartHtmlGrounding::apply($ambiguous,$source,1,$instructions),'<canvas'));
$layout=['elements'=>[
    ['type'=>'chart','series'=>[['name'=>'入库（件）','values'=>[73,106]]],'categories'=>['春季','秋季']],
    ['type'=>'text','size'=>['width'=>440,'height'=>84],'runs'=>[['text'=>'入库（件）春季为73，秋季为106。']]],
    ['type'=>'text','runs'=>[['text'=>'不在选区']]],
]];
$check(PptSourceExhibits::standard($layout,$source,'')===$layout);
$result=PptSourceExhibits::standard($layout,$source,$instructions);
$check($result['elements'][1]['rows'][0][2]['runs'][0]['text']==='106');

$matrixChart = ['type'=>'chart','chart_type'=>'bar','size'=>['width'=>460,'height'=>375],
    'categories'=>['入库（件）','出库（件）'],
    'series'=>[['name'=>'春季','values'=>[73,58]],['name'=>'秋季','values'=>[106,94]]]];
$only = ['elements'=>[['type'=>'group','children'=>[$matrixChart]]]];
$complete = PptSourceExhibits::standard($only,$source,$instructions);
$children = $complete['elements'][0]['children'][0]['children'] ?? [];
$check(array_column($children,'type')===['chart','table']);
$check($children[0]['categories']===$matrixChart['categories'] && array_column($children[0]['series'],'values')===[[73.0,58.0],[106.0,94.0]]);
$check($children[1]['rows'][1][2]['runs'][0]['text']==='94');
$check(PptSourceExhibits::standard($complete,$source,$instructions)===$complete);
$withGap=$only;
$withGap['elements'][0]['children'][0]['series'][1]['values'][0]=null;
$check(PptSourceExhibits::standard($withGap,str_replace('106','0',$source),$instructions)===$withGap);
$check(PptSourceExhibits::standard($only,str_replace('106','105',$source),$instructions)===$only);
$check(PptSourceExhibits::standard($only,$source,'只要图表，不要数据表')===$only);
$check(PptSourceExhibits::standard($only,$source."\n\n".$source,$instructions)===$only);

$page=['presenton_layout'=>$layout,'figures'=>[]];
\app\common\service\app\aigc_ppt\PptCanvasLayout::apply($page,json_encode($layout),json_encode($result),null);
$targets=PptCatalogEditAgent::target(['presenton_layout'=>$layout],'catalog-scope:elements.1');
$check(array_keys($targets)===['elements.1.runs.0.text']);
// A dual layout may contain a second decorative or small supporting chart.
$layoutA=['id'=>'one','elements'=>[['type'=>'chart','size'=>['width'=>500,'height'=>300]]]];
$layoutB=['id'=>'both','elements'=>[
    ['type'=>'chart','chart_type'=>'horizontal_bar','size'=>['width'=>220,'height'=>94]],
    ['type'=>'chart','chart_type'=>'line','size'=>['width'=>415,'height'=>300]],
    ['type'=>'table','size'=>['width'=>400,'height'=>260]],
]];
$layouts=[$layoutA,$layoutB];
$outline=['title'=>'库存变化','summary'=>"|分类|春季|秋季|\n|---|---|---|\n|入库（件）|73|106|\n|出库（件）|58|94|"];
$pair=PptSourceExhibits::pair($outline,$source,$instructions);
foreach ([0, 1] as $selected) {
    $ids=\app\common\service\app\aigc_ppt\PptCatalogStructure::prepare(
        array_map(static fn($layout)=>$layout+['description'=>'Data'], $layouts), [$outline],
        ['original_prompt'=>$source,'instructions'=>$instructions], static fn()=>['slides'=>[$selected]]);
    $check($ids===[$layouts[$selected]['id']]);
    $bound=PptSourceExhibits::bind($layouts[$selected],$pair);
    $check($bound['id']===$ids[0]);
}
$check(!PptSourceExhibits::pair($outline,$source,'仅需要图表，不要数据表'));
$check(!PptSourceExhibits::pair($outline,$source."\n\n".$source,$instructions));
$check(!PptSourceExhibits::pair($outline+['layout'=>'cover'],$source,$instructions));
$check(!PptSourceExhibits::pair($outline,str_replace('94','95',$source),$instructions));
foreach ([[520,320,'chart'],[1050,210,'table']] as [$w,$h,$kind]) {
    $frame=['position'=>['x'=>60,'y'=>52],'size'=>['width'=>$w,'height'=>$h],'type'=>$kind];
    $split=PptSourceExhibits::bind(['elements'=>[$frame]],$pair);
    $box=$split['elements'][0];
    $check($box['size']===$frame['size'] && $box['position']===$frame['position']);
    [$c,$t]=$box['children'];
    $check(count($c['series'])===2 && count($t['rows'])===2);
    $check($t['position']['x']+$t['size']['width']<=$w && $t['position']['y']+$t['size']['height']<=$h);
    $check($c['size']['width']<=$t['position']['x'] || $c['size']['height']<=$t['position']['y']);
    $check(PptSourceExhibits::bind($split,$pair)===$split);
}
$frame['columns']=[['font'=>['opacity'=>0],'runs'=>[['font'=>['opacity'=>0],'text'=>'']]]];
$layered=['components'=>[['elements'=>[
    $frame,['type'=>'vector'],['type'=>'text','name'=>'table_header_first','position'=>['x'=>62,'y'=>56],'size'=>['width'=>50,'height'=>20]],
    ['type'=>'text','name'=>'outside','position'=>['x'=>62,'y'=>8]],
]]]];
$ordered=PptSourceExhibits::bind($layered,$pair);
$check(($ordered['components'][0]['elements'][2]['children'][1]['columns'][0]['runs'][0]['font']['opacity'] ?? 1)>0);
$check(array_column($ordered['components'][0]['elements'],'type')===['vector','text','group']);
$final=PptSourceExhibits::bind($layoutB,$pair);
$check($final['elements'][0]===$layoutB['elements'][0]);
$check($final['elements'][1]['series'][1]['values']==[58,94]);
$check($final['elements'][2]['rows'][0][2]['runs'][0]['text']==='106');
$check(PptSourceExhibits::bind($final,$pair)===$final);

$removed='<section data-slide-type="content"><h2>数据比较</h2><div><canvas id="bad"></canvas><b>春季</b></div>'
    .'<div><p>秋季</p><table><tr><th>不正确的项目</th><th>错误</th></tr><tr><td>假</td><td>4849</td></tr></table></div>'
    .'<script>new Chart(document.getElementById("bad"),{data:{labels:["x"],datasets:[{data:[9999]}]}});</script></section>';
$resolved=PptSmartHtmlGrounding::apply($removed,$source,1,$instructions);
$check(str_contains($resolved,'"datalabels":{"anchor":"end","align":"end"'));
$check(!str_contains($resolved,'4849') && !str_contains($resolved,'9999'));
$check(substr_count($resolved,'<canvas')===1 && substr_count($resolved,'<table')===1 && str_contains($resolved,'[58,94]'));
$check(PptSmartHtmlGrounding::apply($resolved,$source,1,$instructions)===$resolved);
$check(!str_contains(PptSmartHtmlGrounding::apply($removed,$source."\n\n".$source,1,$instructions),'<canvas'));
echo "Source exhibits and element scopes passed\n";

// Multiple source tables can have identical axes. Match one complete matrix, including zeros.
$first="区间\t清晨\t傍晚\n进场（人）\t0\t18\n离场（人）\t2\t11";
$second=str_replace("\t18","\t35",$first);
$many="东馆\n".$first."\n\n西馆\n".$second;
$approved=['layout'=>'chart','summary'=>"|区间|清晨|傍晚|\n|---|---|---|\n|进场（人）|0|35|\n|离场（人）|2|11|"];
$one=PptSourceExhibits::pair(['layout'=>'table','summary'=>$second],$second,$instructions);
$check($one!==[] && PptSourceExhibits::pair($approved,$many,$instructions)===$one);
$transposed=['summary'=>"区间\t进场（人）\t离场（人）\n清晨\t0\t2\n傍晚\t35\t11"];
$check(PptSourceExhibits::pair($transposed,$many,$instructions)===$one);
foreach ([$first."\n\n".$second."\n\n".$second,$first."\n\n".str_replace('35','36',$second)] as $unclear) {
    $check(!PptSourceExhibits::pair($approved,$unclear,$instructions));
}
foreach (['进场（人）',$second."\n\n".$first,str_replace('（人）','（车）',$second)] as $partial) {
    $check(!PptSourceExhibits::pair(['layout'=>'chart','summary'=>$partial],$many,$instructions));
}
$originalChart=['elements'=>[['type'=>'chart','size'=>['width'=>750,'height'=>420]]+$one['chart']]];
$check(PptSourceExhibits::standard($originalChart,$many,$instructions)===$originalChart);
$check(PptSourceExhibits::standard($originalChart,$many,$instructions,['summary'=>$first])===$originalChart);
$bound=PptSourceExhibits::standard($originalChart,$many,$instructions,$approved);
$check(array_column($bound['elements'][0]['children'] ?? [],'type')===['chart','table']);
$check(PptSourceExhibits::standard($bound,$many,$instructions,$approved)===$bound);

// Independently bound queue results can contain a source table or two views of one series.
$raw="区域\t周一\t周二\n甲馆（人）\t0\t31\n乙馆（人）\t25\t16";
$page=['title'=>'登记记录','summary'=>$raw,'layout'=>'table'];
$both='使用图表和原表';
$pair=PptSourceExhibits::pair($page,$raw,$both);
$tab=\app\common\service\app\aigc_ppt\PptCatalogSlide::fillTable(
    ['type'=>'table','size'=>['width'=>850,'height'=>310]],$pair['table']);
$rebind=static fn(array $items)=>PptSourceExhibits::standard(['elements'=>$items],$raw,$both,$page);
$fixed=$rebind([$tab]);
$check($fixed['elements'][0]['type']==='group' && $fixed===$rebind($fixed['elements']));
$check($fixed['elements'][0]['children'][1]['rows'][0][1]['runs'][0]['text']==='0');
$tab['rows'][0][1]['runs'][0]['text']='11';
$check($rebind([$tab])['elements']===[$tab]);
$plot=['type'=>'chart','size'=>['width'=>520,'height'=>420]]+$pair['chart'];
$small=array_replace($plot,['size'=>['width'=>180,'height'=>165],'chart_type'=>'horizontal_bar']);
$check($rebind([$plot,$small])['elements'][0]['type']==='group');
$small['series'][0]['values'][0]=4;
$check($rebind([$plot,$small])['elements']===[$plot,$small]);
$info=['type'=>'text','name'=>'intro_paragraph','runs'=>[['text'=>"周一\n周二\n甲馆（人）\n乙馆（人）"]]];
$head=['type'=>'text','name'=>'section_heading','runs'=>[['text'=>'']]];
$draft=['title'=>$page['title'],'presenton_layout'=>['id'=>'summary','elements'=>[$head,$plot,$info]]];
$finish=static fn($p)=>\app\common\service\app\aigc_ppt\PptCatalogNarrative::completePage($p,$page,$raw,[$raw],true);
$improved=$finish($draft);
$check($improved['presenton_layout']['elements'][0]['runs'][0]['text']===$page['title']);
$check(str_contains($improved['presenton_layout']['elements'][2]['runs'][0]['text'],'周一为0'));
$check($finish($improved)===$improved);
$draft['object_edits']=['manual'];
$check($finish($draft)===$draft);
