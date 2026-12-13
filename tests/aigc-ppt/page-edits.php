<?php
declare(strict_types=1);

use app\common\service\app\aigc_ppt\PptPageEdits;

require dirname(__DIR__,2).'/vendor/autoload.php';
function verifyPage(bool $ok): void { if (!$ok) throw new RuntimeException('Page save contract'); }
$layout = PptPageEdits::blank();
$layout['components'][] = ['elements'=>[['type'=>'chart','categories'=>['甲','乙'],'series'=>[['name'=>'指标','values'=>[12,24]]]]]];
$pages = PptPageEdits::identify(7,array_fill(0,3,PptPageEdits::newPage($layout)));
[$a,$b,$c] = array_column($pages,'slide_id');
$pages[1]['notes']='备注';
$project=['id'=>7,'title'=>'试验','attempt'=>7,'status'=>'success','stage'=>'render','page_count'=>3,
    'slides'=>json_encode($pages),'outline'=>'[]'];
$layout['components'][0]['elements'][0]['series'][0]['values'][0]=13;
$request=['revision'=>7,'operation_id'=>'op','slide_order'=>[$a,$b,$c,'copy'],'operations'=>[
    ['op'=>'duplicate','source'=>$b,'new_id'=>'copy'],['op'=>'layout','slide_id'=>'copy','value'=>$layout],
]];
$apply = static fn($input,$options=[],$max=5)=>PptPageEdits::apply($project,$options,$input,$max,
    static fn()=>throw new RuntimeException('Unexpected asset lookup'));
$result=$apply($request);
verifyPage($result['slides'][1]['presenton_layout']['components'][0]['elements'][0]['series'][0]['values'][0]===12);
verifyPage($result['slides'][3]['presenton_layout']===$layout && $result['slides'][3]['notes']==='备注');
verifyPage($apply($request,$result['options'])===null);
$other=$request;
$other['slide_order']=[$c,$a,$b,'copy'];
verifyPage(isset($apply($other,['standard_failed_assets'=>[1=>['slot'=>[]]]])['options']['standard_failed_assets'][2]));
foreach ([[$other,$result['options']],[$request,[],3],[['revision'=>6]+$request],
    [['slide_order'=>[$a,$a,$b,'copy']]+$request],[['slide_order'=>[$a,$b,$c,'foreign']]+$request]] as $bad) {
    try { $apply(...$bad); throw new RuntimeException('Accepted invalid save'); } catch (InvalidArgumentException) {}
}
echo "Page identities, atomic edits, slot remap, replay and conflicts passed\n";

$html='<section class="relative w-[1280px] h-[720px] overflow-hidden" data-slide-type="title"><h1>原稿</h1></section>';
$smart=\app\common\service\app\aigc_ppt\PptSmartHtml::slide($html,0,['include_title'=>true,'include_toc'=>false]);
$smart['notes']='保留讲者备注';
$smart['slide_id']='first';
$smartProject=['slides'=>json_encode([$smart]),'page_count'=>1]+$project;
$changed=PptPageEdits::apply($smartProject,['include_title'=>true,'include_toc'=>false],[
    'revision'=>7,'operation_id'=>'copy-title','slide_order'=>['first','second'],'operations'=>[
        ['op'=>'duplicate','source'=>'first','new_id'=>'second'],
        ['op'=>'html','value'=>str_replace('原稿','新稿',$html),'slide_id'=>'second'],
    ]
],4,static fn()=>[]);
verifyPage($changed['slides'][0]['title']==='原稿' && $changed['slides'][1]['title']==='新稿');
verifyPage($changed['slides'][1]['notes']==='保留讲者备注');
