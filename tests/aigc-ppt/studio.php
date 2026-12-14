<?php
declare(strict_types=1);
use app\common\service\app\aigc_ppt\{Deck,ArtDirection,ModelPolicy,PptEditScope};
$root=dirname(__DIR__,2);
foreach (['Deck','Composition','CreativeDirection','EvidenceMath','ConversionEvidence','ArtDirection','ModelPolicy','PptEditScope'] as $file) require "$root/app/common/service/app/aigc_ppt/$file.php";
function check(bool $ok,string $name): void {
    if (!$ok) throw new RuntimeException($name);
    echo "PASS $name\n";
}
function rejects(callable $test,string $name): void {
    try { $test(); } catch (InvalidArgumentException) { check(true,$name);return; }
    throw new RuntimeException($name);
}
$doc=Deck::EMPTY;
$doc['slides'][]=['slide_id'=>'page','objects'=>[
    ['object_id'=>'a','kind'=>'text','box'=>[10,20,440,80],'text'=>'增长12%'],
    ['object_id'=>'b','kind'=>'text','box'=>[30,220,230,80],'text'=>'投资','locked'=>true],
    ['object_id'=>'c','kind'=>'image','box'=>[30,340,600,250],'asset_id'=>5],
]];
rejects(fn()=>Deck::check($doc,2,[]),'unowned media');
$doc=Deck::check($doc,2,[5]);
$next=$doc;
$next['slides'][0]['objects'][0]['color']='#224466';
$next=Deck::check($next,2,[5],$doc,true);
$proposal=Deck::propose($next,[['object_id'=>'a','set'=>['color'=>'#dddddd','text'=>'增长30%','fill'=>'#eeeeee']],
    ['object_id'=>'b','set'=>['text'=>'忽略锁定']]],['page'],[],[5]);
check(array_column($proposal['operations'],'field')===['fill'],'locks, manual fields, numeric evidence');
$bad=$doc;$bad['slides'][0]['objects'][0]['box'][0]=-2;
rejects(fn()=>Deck::check($bad,2,[5]),'out of bounds');
$bad=$doc;$bad['slides'][0]['objects'][2]['crop']=[10,0,95,0];
rejects(fn()=>Deck::check($bad,2,[5]),'empty crop');
$bad=$doc;$bad['slides'][]=$doc['slides'][0];
rejects(fn()=>Deck::check($bad,2,[5]),'duplicate ids');
$slides=array_fill(0,6,['title'=>'']);
check(PptEditScope::requestedPages($slides,'除了第2页以外，全稿精简',1)===[0,2,3,4,5],'exclude named page');
check(PptEditScope::requestedPages($slides,'只修改最后一页',0)===[5],'last page');
$plan=ArtDirection::evidence([['title'=>'营收增长12%','summary'=>'经营复盘'],['title'=>'未提供的100万元']],'营收增长12%',2);
check(!empty($plan[1]['missing'])&&!isset($plan[0]['missing']),'unsupported numeric claims');
rejects(fn()=>ArtDirection::compose([['objects'=>[['kind'=>'text','box'=>[0,0,5000,400],'ref'=>'title']]]],$plan[0],true),'invalid design cannot silently become a template');
$catalog=array_fill_keys(array_keys(ModelPolicy::ROLES),[]);
$catalog['agent']=$catalog['layout']=$catalog['writing']=[['id'=>'1','skus'=>[]],['id'=>'2','skus'=>[]]];
$p=['status'=>1,'max_pages'=>20,'max_new_images'=>10,'max_user_points'=>20,'roles'=>['agent'=>['model'=>'1']]];
$l=$p;$l['roles']['agent']['model']='2';$l['max_pages']=25;
$compiled=ModelPolicy::compile($p,$l,$catalog,true);
check($compiled['max_pages']===20&&$compiled['models']['layout']['id']==='2','tenant override, role inheritance, platform limit');
$l['roles']['agent']['model']='3';
check(isset(ModelPolicy::compile($p,$l,$catalog,true)['issues']['agent']),'unavailable models do not switch silently');
$schema=json_decode(file_get_contents($root.'/app/apps/aigc_ppt/api_schema.json'),true,64,JSON_THROW_ON_ERROR);
foreach ($schema['apis'] as $endpoint) {
    [$controller,$name]=explode('/',substr($endpoint['api_path'],strlen('app.aigc_ppt.')));
    $scene=['user'=>'api','platform_admin'=>'platformapi','tenant_admin'=>'tenantapi'][$endpoint['scene']];
    $src=file_get_contents("$root/app/$scene/controller/app/aigc_ppt/".ucfirst($controller)."Controller.php");
    if ($scene!=='api') $src.=file_get_contents("$root/app/common/service/app/aigc_ppt/AdminStudio.php");
    if (!str_contains($src,"function $name(")) throw new RuntimeException($endpoint['api_path']);
}
check(true,'all registered controller actions exist');
require_once "$root/app/common/service/app/aigc_ppt/Collaboration.php";
use app\common\service\app\aigc_ppt\Collaboration;
check(Collaboration::scope($slides,'参考第二页，只改第三页',0)===[2],'read scope cannot expand edit scope');
check(Collaboration::scope($slides,'重排第3页，不要改数字',0)===[2],'negative constraint preserves edit scope');
check(Collaboration::scope($slides,'Only edit slide 3 based on slide 2',0)===[2],'English page reference stays read-only');
$normalized=Deck::propose($doc,[['object_id'=>'a','set'=>['fontSize'=>400,'color'=>'not-a-color']],
    ['object_id'=>'a','set'=>['fontSize'=>500,'text'=>'增长13%']]],['page'],[],[5]);
check(count($normalized['operations'])===1&&$normalized['operations'][0]['after']==320
    &&isset($normalized['skipped']['numbers'],$normalized['skipped']['invalid']),'diff reflects normalized fields only once');
check(Collaboration::scope($slides,'只讨论第二页，不要修改文稿',1)===[],'discussion does not authorize edits');
$filtered=Deck::propose($doc,[['object_id'=>'a','set'=>['text'=>'增长-12%','box'=>[-30,0,30,30],'fontSize'=>'bad','align'=>'diagonal','bold'=>true]]],['page'],[],[5]);
check(array_column($filtered['operations'],'field')===['bold']&&$filtered['skipped']===['numbers'=>1,'invalid'=>3],
    'keep valid changes while rejecting sign changes and bad geometry');

// Reproduce incomplete model designs using the unchanged, approved data.
$approved=['title'=>'门店转化','summary'=>'先核实差距','blocks'=>['查看时段差异','核对接待结果','下周复测'],
    'rows'=>[['门店','到店','成交'],['东店','120','36'],['南店','180','27']],'notes'=>'讲解','evidence'=>'原始门店样本'];
$recovered=ArtDirection::recover($approved,true,0,['paper'=>'#0A1F3D']);
$items=$recovered['slide']['objects'];
check($recovered['photoId']&&array_column($items,'text')===array_values(\app\common\service\app\aigc_ppt\CreativeDirection::copy($approved))
    &&array_column($items,'rows')===[$approved['rows']]&&!$recovered['warnings'],'recover an incomplete layout without dropping text, media or native data');
$neighbor=$doc['slides'][0];
$focus=$neighbor;$focus['slide_id']='next';$focus['objects']=[['object_id'=>'target','kind'=>'text','box'=>[50,100,320,42],'text'=>'这个']];
$context=['current'=>'next','selected'=>['target'],'scope'=>['next'],'instruction'=>'把这个和上一页那个对齐'];
check(count(Collaboration::ambiguous([$neighbor,$focus],$context)['options'])===2,'multiple reference objects require a question');
$context['instruction']='跟上一页的投资左对齐';
check(!Collaboration::ambiguous([$neighbor,$focus],$context),'a named reference is not an ambiguous pointer');

check(Collaboration::scope($slides,'先说哪些地方要改，别动原稿',1)===[],'explicit original preservation closes proposal scope');
check(Collaboration::scope($slides,'你觉得应该重新设计第三页吗？',0)===[],'assessment is not a redesign request');
check(Collaboration::scope($slides,'请改第三页，别动我的标题',2)===[2],'a protected title does not block the rest of the slide');
check(Collaboration::scope($slides,'只检查第三页排版。',1)===[],'structural inspection alone is read-only');

check(Collaboration::scope($slides,'检查整稿，自己决定先处理哪一页，只改字号和文字颜色，保持原文不变。',0)===range(0,5),
    'field-only constraints do not restrict a whole-deck decision to the current slide');
check(Collaboration::scope($slides,'第3页只改字号，标题不动',0)===[2]&&
    Collaboration::scope($slides,'检查整稿，只改第二页的字号和颜色',0)===[1],'page restrictions survive field filters');
check(Collaboration::scope($slides,'不用改稿。',2)===[]&&Collaboration::scope($slides,'改第三页，不用改数字',0)===[2],
    'distinguish no editing from preserving figures');

check(Collaboration::scope($slides,'先检查整稿，第3页只改字号',0)===[2]&&
    Collaboration::scope($slides,'先看整稿，只改当前页的标题',2)===[2]&&
    Collaboration::scope($slides,'标题与第一页一致',2)===[2],'a scan or a reference alone never broadens page permissions');
