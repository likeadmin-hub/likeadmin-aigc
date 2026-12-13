<?php
declare(strict_types=1);
use app\common\service\app\aigc_ppt\{ArtDirection,CreativeDirection,Deck,ModelPolicy,SlideProof,VisualCheck};
require __DIR__.'/studio.php';
foreach (['VisualCheck','SlideProof'] as $file) require "$root/app/common/service/app/aigc_ppt/$file.php";
$m=['id'=>'42','sku'=>['id'=>3,'quality'=>'1K','ratios'=>['auto','16:9','1:1','3:4','2:3']]];
foreach ([[400,602,'2:3'],[520,543,'1:1'],[453,573,'3:4']] as [$w,$h,$ratio]) {
    check(ModelPolicy::imageSelection($m,$w/$h)['ratio']===$ratio,'nearest supported '.$ratio);
}
$choice=['concepts'=>['甲','乙'],'choice'=>2,'paper'=>'#123456','shots'=>[
    ['page'=>4,'scene'=>'细节'],['page'=>2,'scene'=>'街道','asset'=>1],['page'=>1,'scene'=>'背景']]];
$art=CreativeDirection::select($choice,4,1,[8]);
check($art['direction']['concept']==='乙'&&array_keys($art['scenes'])===[4,2]&&$art['scenes'][2]['asset']===8,'art direction and image priority from model');
check(!CreativeDirection::select($choice,4,0,[])['scenes'],'no pictures when forbidden');
$raw=['title'=>'长期观察','summary'=>'按来源区分','blocks'=>['真实值0','增长99%'],
    'rows'=>[['季度','占比（%）'],['第三季度',0],['Q1','18%'],['Q4','99']]];
$p=ArtDirection::evidence([$raw],'Q1 18%，Q3 0％，真实值0',1)[0];
check(array_column(array_slice($p['rows'],1),1)===['18','','0','']&&$p['missing']&&$p['blocks']===['真实值0','增长[XX]'],'verified zero, missing quarters and invented percentages');
$objects=[['kind'=>'data','chart'=>'line','box'=>[560,95,640,350]]];
foreach (array_keys(CreativeDirection::copy($p)) as $i=>$key) $objects[]=['kind'=>'text','ref'=>$key,'box'=>[80,70+90*$i,408,70],'fontSize'=>28,'font'=>'Arial'];
$layout=ArtDirection::compose([['objects'=>$objects]],$p,false);
$slide=$layout['slide'];$o=$slide['objects'][1];
check($o['name']==='heading'&&$o['text']===$raw['title']&&$o['font']==='Arial'&&$slide['objects'][0]['kind']==='chart','editable text and native chart from content binding');
$update=[['object_id'=>$o['object_id'],'set'=>['box'=>[-1,0,60,80],'text'=>'伪造','color'=>'#142435']]];
$accepted=VisualCheck::revise([$slide],$update);
check(array_column($accepted['changes'],'field')===['color'],'visual review only changes safe styles');
$slide['objects'][1]['manual_fields']=['color'];
check(!VisualCheck::revise([$slide],$update),'human edits preserved');
if(SlideProof::available()){
    $jpeg=SlideProof::jpeg(1,1,$slide);
    check(array_slice(getimagesizefromstring($jpeg),0,2)===[1280,720],'rendered vision input');
}
$concept=CreativeDirection::select(['concepts'=>[['title'=>'A'],['name'=>'B','description'=>'details']],'choice'=>'B'],2,0,[]);
check($concept['choice']===2,'named concept chosen by designer');
rejects(fn()=>CreativeDirection::select(['concepts'=>['one','two'],'choice'=>'unknown'],2,0,[]),'never guess an undesignated concept');
$facts='铜样本共40件，合格8件；银样本共60件，合格6件';
$evidence=[['title'=>'检查','evidence'=>$facts,'rows'=>[['类别','数量','合格数'],['铜',40,8],['银',60,6]]],
    ['title'=>'结果','summary'=>'合计100件，合格14件，合格占14%，差10个百分点，误差99%','rows'=>[['类别','合格率（%）'],['铜',20],['银',10]]]];
$proof=ArtDirection::evidence($evidence,$facts,2);
check($proof[1]['summary']==='合计100件，合格14件，合格占14%，差10个百分点，误差[XX]'&&$proof[1]['rows'][1][1]==='20','derive only recomputed totals and shares');
$evidence[0]['rows'][1][2]=7;
check(ArtDirection::evidence($evidence,$facts,2)[1]['rows'][1][1]==='','unverified inputs cannot substantiate a percentage');
$p=$l;
$p['review_rounds']=1;$p['review_seconds']=160;$l['review_rounds']=2;$l['review_seconds']=300;
$limits=ModelPolicy::compile($p,$l,$catalog,true);
check($limits['review_rounds']===1&&$limits['review_seconds']===160,'respect platform review limits');
check(in_array('大面积色块缺少内容',ArtDirection::inspect(['background'=>'#ffffff','objects'=>[
    ['kind'=>'shape','box'=>[400,10,310,520],'fill'=>'#202428']
]]),true),'empty visual panels are reported to the designer');
check(!ArtDirection::supported('10万元','差10个百分点')&&!ArtDirection::supported('10个百分点','10%'),'distinguish percentage points and standalone amounts');
