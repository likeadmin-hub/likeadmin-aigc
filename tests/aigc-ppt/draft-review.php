<?php
declare(strict_types=1);

use app\common\service\app\aigc_ppt\{PptDraftReview,PptSmartHtml,PptCatalogSlide};
require dirname(__DIR__,2).'/vendor/autoload.php';

$project=['attempt'=>4,'stage'=>'render','status'=>'success','phase'=>'','source'=>"月份\t一月\t二月\n库存（件）\t114\t128\n销量（件）\t96\t87"];
$options=['page_format'=>PptSmartHtml::FORMAT,'draft_review_attempt'=>4,'include_title'=>false,'include_toc'=>false,
    'instructions'=>'仅使用原始资料，中文，图表和数据表一起展示。'];
$check=static function(bool $ok) { if (!$ok) throw new RuntimeException('Draft review mismatch'); };
$check(PptDraftReview::pending($project,$options));
foreach ([['attempt'=>5],['status'=>'running'],['phase'=>'edited'],['source'=>''],['stage'=>'outline']] as $patch) {
    $check(!PptDraftReview::pending($patch+$project,$options));
}
$check(!PptDraftReview::pending($project,[]));
$check(!PptDraftReview::pending($project,['edit_receipts'=>['saved']]+$options));
$html='<section data-slide-type="content" data-slide-title="月度对比" class="relative h-[720px] w-[1280px] overflow-hidden"><span>内部简报 · 库存</span><h2>一月二月库存、销量对比</h2><div><div><div><span class="bg-blue"></span><span>库存</span></div><div><span class="bg-green"></span><span>销量</span></div></div></div><div class="relative flex-1"></div><div class="border-t text-xs">数据来源：未提供的文件</div><div class="flex-1 border rounded-lg overflow-hidden"></div><p>需求明显增长。</p></section>';
$slides=[['html'=>$html,'title'=>'月度对比','notes'=>'保留备注']];
$next=PptDraftReview::apply($slides,$project['source'],$options);
$check(substr_count($next[0]['html'],'<table')===1 && str_contains($next[0]['html'],'[114,128]'));
$check(str_contains($next[0]['html'],'<span>库存</span>') && !str_contains($next[0]['html'],'内部简报'));
$check(!str_contains($next[0]['html'],'bg-blue') && !str_contains($next[0]['html'],'未提供的文件'));
$check(!str_contains($next[0]['html'],'明显增长') && $next[0]['notes']==='保留备注');
$check(PptDraftReview::apply($next,$project['source'],$options)===$next);
$check(PptDraftReview::apply($slides,$project['source'],['page_format'=>PptCatalogSlide::FORMAT]+$options)===$slides);
echo "Draft projection, revision, preservation and idempotency passed.\n";

$node=static fn(string $name,string $text)=>['type'=>'text','name'=>$name,'runs'=>[['text'=>$text]],
    'size'=>['width'=>300,'height'=>22],'font'=>['size'=>16,'line_height'=>1.3]];
$cover=['id'=>'opening','elements'=>[$node('title','设备清单'),$node('cover_subtitle',' 设备清单（')]];
$cover['elements'][1]['runs'][]=['text'=>'内部复核）','font'=>['bold'=>true]];
$coverFit=static fn(array $layout,string $source)=>\app\common\service\app\aigc_ppt\PptCatalogFit::coverSubtitle($layout,'设备清单',$source);
$trimmed=$coverFit($cover,'设备清单（内部复核）');
$check($trimmed['elements'][1]['runs']===[['text'=>''],['text'=>'内部复核','font'=>['bold'=>true]]]);
$check($coverFit($trimmed,'设备清单（内部复核）')===$trimmed);
$check($coverFit($cover,'设备清单')===$cover);
$cover['elements'][1]=$node('subtitle','设备清单涉及多个仓库');
$check($coverFit($cover,'设备清单涉及多个仓库')===$cover);
$cover['elements'][1]=$node('subtitle','设备清单');
$check($coverFit($cover,'设备清单')['elements'][1]['runs'][0]['text']==='');
$cover['elements'][0]=$node('title','');
$check($coverFit($cover,'设备清单')===$cover);
$heading=$node('stage_heading','完成验收');
$heading['runs'][0]['font']=['size'=>16,'bold'=>true];
$desc=$node('stage_description','');
$desc['size']['height']=66;
$flex=['elements'=>[['type'=>'flex','direction'=>'column','gap'=>9,'children'=>[$heading,$desc]]]];
$balance=static fn(array $layout)=>\app\common\service\app\aigc_ppt\PptCatalogFit::sparseSteps($layout);
$next=$balance($flex);
[$label,$remaining]=$next['elements'][0]['children'];
$check($label['font']['size']>16 && $label['font']['size']===$label['runs'][0]['font']['size']);
$check($label['size']['height']+$remaining['size']['height']==88 && $next['elements'][0]['gap']===9);
$check($balance($next)===$next);
$flex['elements'][0]['children'][1]['runs'][0]['text']='根据计划复核';
$check($balance($flex)===$flex);

$fitSpace=static fn(array $layout)=>\app\common\service\app\aigc_ppt\PptCatalogSpacing::balance($layout);
$marker=['type'=>'group','size'=>['width'=>60,'height'=>64]];
$row=['type'=>'flex','direction'=>'row','size'=>['height'=>100,'width'=>540],
    'children'=>[$marker, $next['elements'][0]]];
$rail=['type'=>'flex','direction'=>'column','justify_content'=>'center','gap'=>10,
    'size'=>['width'=>540,'height'=>520],'children'=>[$row,$row,$row]];
$layout=['elements'=>[$rail]];
$balanced=$fitSpace($layout);
$rows=$balanced['elements'][0];
$check($rows['gap']>10 && 300+2*$rows['gap']<520 && $fitSpace($balanced)===$balanced);
$check($rows['children'][0]['children'][0]===$marker);
[$big,$small]=$rows['children'][0]['children'][1]['children'];
$check($big['size']['height']==64 && $big['alignment']['vertical']==='center'
    && $big['size']['height']+$small['size']['height']==88 && $small['runs']===$remaining['runs']);
$other=$layout;
$other['elements'][0]['children'][2]['children'][1]['children'][1]['name']='unrelated';
$check($fitSpace($other)===$other);
$other=$layout;
$other['elements'][0]['size']['height']=322;
$check($fitSpace($other)===$other);

$surface=['type'=>'image','fit'=>'fill','decorative'=>true,'size'=>['width'=>600,'height'=>400]];
$data=['type'=>'group','position'=>['x'=>60,'y'=>50],'size'=>['width'=>480,'height'=>300],
    'children'=>[
        ['type'=>'chart','position'=>['x'=>0,'y'=>0],'size'=>['width'=>480,'height'=>180],'series'=>[['values'=>[0,5,12]]]],
        ['type'=>'table','position'=>['x'=>0,'y'=>192],'size'=>['width'=>480,'height'=>108],'rows'=>[['0','5','12']]],
    ]];
$panel=['elements'=>[['type'=>'group','size'=>$surface['size'],'children'=>[$surface,$data]]]];
$roomy=$fitSpace($panel);
$inside=$roomy['elements'][0]['children'][1];
$check($inside['size']['width']>480 && $inside['size']['height']>300 && $roomy===$fitSpace($roomy));
$check($inside['children'][0]['series']===$data['children'][0]['series']
    && $inside['children'][1]['rows']===$data['children'][1]['rows']
    && $inside['children'][1]['position']['y']-$inside['children'][0]['size']['height']==12);
$panel['elements'][0]['children'][0]['decorative']=false;
$check($fitSpace($panel)===$panel);

$ordered=['复核明细','交接档案'];
$card=static function ($label) use ($node) {
    $title=$node('item_heading',$label);
    $detail=$node('item_description','');
    $detail['size']['height']=76;
    return ['type'=>'flex','direction'=>'column','size'=>['width'=>300,'height'=>100],
        'children'=>[$title,$detail]];
};
$applyActions=static function ($layout,$values) {
    $page=['presenton_layout'=>$layout];
    \app\common\service\app\aigc_ppt\PptCatalogSpacing::actions($page,$values);
    return $page['presenton_layout'];
};
$stack=['elements'=>array_map($card,$ordered)];
$tall=$applyActions($stack,$ordered);
$check($tall['elements'][0]['children'][0]['font']['size']>16 && $applyActions($tall,$ordered)===$tall);
$check($applyActions($stack,array_reverse($ordered))===$stack);
$stack['elements'][0]['children'][1]['runs'][0]['text']='逐行比对原始单据';
$check($applyActions($stack,$ordered)['elements'][0]===$stack['elements'][0]);

$icon=['type'=>'image','position'=>['x'=>8,'y'=>14],'size'=>['width'=>32,'height'=>32],
       'is_icon'=>true,'data'=>'/api/app.aigc_ppt.template_catalog/asset?key=shared&file=placeholder.svg&version=1'];
$tiles=[];
foreach ($ordered as $label) {
    [$head,$detail]=$card($label)['children'];
    $head['position']=['x'=>55,'y'=>10];
    $detail['position']=['x'=>55,'y'=>38];
    $tiles[]=['type'=>'group','size'=>['width'=>380,'height'=>120],'children'=>[$icon,$head,$detail]];
}
$tiles[1]['children'][0]['data']='original.svg';
$stack=['elements'=>[['type'=>'flex','direction'=>'column','justify_content'=>'flex-start','gap'=>10,
    'size'=>['width'=>380,'height'=>360],'children'=>$tiles]]];
$fit=$applyActions($stack,$ordered);
$check($fit===$applyActions($fit,$ordered) && $fit['elements'][0]['gap']>10);
$check($fit['elements'][0]['children'][0]['children'][0]['runs'][0]['text']==='1');
$check($fit['elements'][0]['children'][1]['children'][0]===$tiles[1]['children'][0]);

$caption=$node('summary_text',"周一 4\n周二 5");
$caption['size']['height']=110;
\app\common\service\app\aigc_ppt\PptCatalogSpacing::caption($caption);
$check($caption['font']['size']>16 && $caption['alignment']['vertical']==='center');
$intro=$node('section_heading','验收流程');
$intro['position']=['x'=>0,'y'=>0];
$body=$node('body_paragraph','复核明细，交接档案。');
$body['position']=['x'=>0,'y'=>32];
$body['size']['height']=180;
$stack['components']=[['elements'=>[$intro,$body]]];
$center=$applyActions($stack,$ordered);
$check($applyActions($center,$ordered)===$center);
[$intro,$body]=$center['components'][0]['elements'];
$check($intro['alignment']['vertical']==='center' && $body['position']['y']+$body['size']['height']==212
    && $body['runs'][0]['text']==='');
$src="维护说明（初稿）\n类别\t一月\t二月\n记录\t1\t2";
$opening=['id'=>'opening','elements'=>[$node('primary_heading','维护说明'),$node('supporting_paragraph','维护说明（初稿）'),$node('presenter_metadata','类别')]];
$brief=['layout'=>'cover','title'=>'维护说明','summary'=>'维护说明（初稿）'];
$testCover=static fn($source)=>\app\common\service\app\aigc_ppt\PptCatalogNarrative::completePage(
    ['presenton_layout'=>$opening],$brief,$source,[$source])['presenton_layout']['elements'];
$check($testCover($src)[1]['runs'][0]['text']==='初稿' && $testCover($src)[2]['runs'][0]['text']==='');
$check($testCover($src."\n\n汇报人：类别")[2]['runs'][0]['text']==='类别');

$label=$node('summary_text','客流量：东门为11，南门为14，北门为0。');
$label['size']=['width'=>275,'height'=>150];
$original=$label['runs'][0]['text'];
\app\common\service\app\aigc_ppt\PptCatalogSpacing::caption($label);
$wrapped=$label['runs'][0]['text'];
$check(str_contains($wrapped,"\n") && str_replace("\n",'',$wrapped)===$original);
foreach (explode("\n",$wrapped) as $line) $check((bool)preg_match('/[，：。]$/uD',$line));
