<?php
declare(strict_types=1);

use app\common\service\app\aigc_ppt\{ArtDirection,CreativeDirection,Deck,DesignReview,StudioCheck};
use app\common\service\app\aigc_llm\agent\CreativePresentationSources as Sources;

require dirname(__DIR__,2).'/vendor/autoload.php';
function proof(bool $ok,string $why): void {
    if (!$ok) throw new RuntimeException($why);
}

$logo=['id'=>452,'role'=>'logo','kind'=>'image'];
$other=['id'=>101,'role'=>'source','kind'=>'image'];
foreach (['第一页封面放入我选定的标志 A 版原图','请将标志放在第一页','Use the logo on the cover'] as $request) {
    proof(Sources::coverLogo($request,[$other,$logo])===452,'cover '.$request);
}
foreach (['不要把标志放在封面','封面不用标志','第二页放标志','封面图片仅作参考','do not put a logo on the cover'] as $request) {
    proof(Sources::coverLogo($request,[$logo])===null,'negated or ambiguous '.$request);
}
proof(Sources::coverLogo('封面放标志',[$logo,['id'=>102]+$logo])===null,'ambiguous logo');
$design=['scenes'=>[1=>['asset'=>0,'scene'=>'收费新图'],2=>['asset'=>15,'scene'=>'活动现场']]];
CreativeDirection::placeCover($design,[15],[16=>'cover']);
proof($design['scenes'][1]['asset']===0,'substituted an unavailable file');
CreativeDirection::placeCover($design,[15,16],[16=>'cover']);
proof(array_column($design['scenes'],'asset')===[16,15],'mark / other page');
$image=['kind'=>'image','box'=>[160,200,400,300],'asset_id'=>16,'fit'=>'cover','object_id'=>'img'];
$protected=['locked'=>true,'object_id'=>'keep']+$image;
$otherImage=['asset_id'=>15,'object_id'=>'other']+$image;
foreach ([1,2,.5] as $aspect) {
    $slide=['slide_id'=>'page1','objects'=>[$image,$protected,$otherImage]];
    ArtDirection::fitProjectLogo($slide,16,(float)$aspect);
    [$x,$y,$w,$h]=$slide['objects'][0]['box'];
    proof($w/$h==$aspect&&$x+$w/2==360&&$y+$h/2==350&&$w<=400&&$h<=300,'letterbox ratio');
    proof($slide['objects'][1]===$protected&&$slide['objects'][2]===$otherImage,'manual or other asset changed');
    $checked=Deck::check(['schema_version'=>'deck.v2','slides'=>[$slide]],1,[15,16]);
    proof(empty($checked['slides'][0]['objects'][0]['fit'])&&!array_sum($slide['objects'][0]['crop']),'cropped mark');
}
echo "PASS unique mark, negative and ambiguous placement, true aspect, source and lock preservation\n";

$cover=['title'=>'社区书屋','summary'=>'周末阅读邀请','blocks'=>['社区书屋','周末阅读邀请','志愿者招募'],
    'evidence'=>'','visual'=>'','notes'=>'','rows'=>[]];
$plan=[$cover,$cover];
CreativeDirection::checkDraft($plan,'做一份社区阅读邀请');
proof($plan[0]['blocks']===['志愿者招募']&&$plan[1]===$cover,'cover duplicate text');
foreach (['保留重复文字','照抄原文','请制作模板'] as $request) {
    $plan=[$cover];
    CreativeDirection::checkDraft($plan,$request);
    proof($plan[0]===$cover,'unexpected edit to supplied template');
}

$copy=['blocks'=>['试读共享｜陈列本期书目','联动｜共同设计主题','互推｜介绍活动','邀请您一起参与']]+$cover;
$items=[['kind'=>'text','name'=>'heading','text'=>$copy['title'],'fontSize'=>45,'box'=>[100,80,1080,60]],
    ['kind'=>'text','text'=>$copy['summary'],'fontSize'=>28,'box'=>[100,150,1080,40]]];
for ($i=0;$i<3;++$i) {
    $x=100+$i*350;$y=250+$i*70;
    $items[]=['kind'=>'shape','fill'=>'#F5F0E6','box'=>[$x,$y,300,300]];
    $items[]=['kind'=>'text','text'=>$copy['blocks'][$i],'fontSize'=>16,'box'=>[$x+30,$y+30,240,40]];
}
$items[]=['kind'=>'text','text'=>$copy['blocks'][3],'fontSize'=>30,'box'=>[100,650,1080,40]];
foreach ($items as $k=>&$item) $item+=['object_id'=>'obj'.$k,'color'=>'#2C4A4B'];
unset($item);
$s=['slide_id'=>'second','background'=>'#FFFFFF','objects'=>$items];
$replacement=StudioCheck::alternative($s,[],$copy,null,['paper'=>'#F5F0E6'],true,'社区活动');
proof(is_array($replacement)&&!DesignReview::signals($replacement['slide']),'small text on repeated cards');
proof(array_column($replacement['slide']['objects'],'text')===array_values(CreativeDirection::copy($copy)),'lost copy');
proof(!StudioCheck::alternative($s,[],$copy,null,[],true,'请保持三张卡片'),'explicit style');
proof(!StudioCheck::alternative($s,['fixed_size'=>true],$copy,null,[],true,'邀请'),'font lock');
echo "PASS exact cover repetition only on generated copy and local readable alternative for cramped repeated cards\n";
