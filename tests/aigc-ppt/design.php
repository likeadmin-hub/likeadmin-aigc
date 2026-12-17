<?php
declare(strict_types=1);
use app\common\service\app\aigc_ppt\{ArtDirection,CreativeDirection,Deck,ModelPolicy,SlideProof,VisualCheck};
require __DIR__.'/studio.php';
require_once "$root/app/common/service/app/aigc_ppt/DesignDirector.php";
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
$legacy=array_replace($l,['review_rounds'=>3]);
check(ModelPolicy::compile($legacy,$legacy,$catalog,true)['review_rounds']===2
    &&ModelPolicy::compile($legacy,$legacy,$catalog,false)['review_rounds']===2,'legacy and admin previews respect the two-round worker limit');
check(ModelPolicy::compile($legacy,array_replace($l,['review_rounds'=>0]),$catalog,true)['review_rounds']===0,'tenant may disable automatic review');
check(in_array('大面积色块缺少内容',ArtDirection::inspect(['background'=>'#ffffff','objects'=>[
    ['kind'=>'shape','box'=>[400,10,310,520],'fill'=>'#202428']
]]),true),'empty visual panels are reported to the designer');
check(!ArtDirection::supported('10万元','差10个百分点')&&!ArtDirection::supported('10个百分点','10%'),'distinguish percentage points and standalone amounts');

use app\common\service\app\aigc_ppt\Composition;
$base=Deck::check(['schema_version'=>'deck.v2','slides'=>[['slide_id'=>'p','notes'=>'讲者备注','objects'=>[
    ['kind'=>'text','object_id'=>'a','box'=>[20,30,420,80],'text'=>'复调'],
    ['kind'=>'shape','object_id'=>'d','box'=>[230,510,400,128],'fill'=>'#123456'],
    ['kind'=>'chart','object_id'=>'z','box'=>[10,270,660,200],'rows'=>[['部','时长'],['弦','13']]],
    ['kind'=>'text','object_id'=>'f','box'=>[1110,646,126,50],'text'=>'保留','locked'=>true],
]]]],1,[]);
$orig=$base['slides'][0];
$one=['label'=>'对位','objects'=>[['shape',80,55,80,80,'#eeeeff','ellipse'],['data1',650,210,560,310,'bar','#883311',24],['t1',165,196,320,166,76,'#122334',700]]];
$two=['label'=>'齐奏','objects'=>[['t1',400,40,480,150,94,'#151515',700,'center'],['data1',160,230,920,370]]];
$drafts=Composition::drafts($orig,['candidates'=>[$one,$two]]);
check(count($drafts)===2&&$drafts[0]['slide']['objects'][0]['geometry']==='ellipse','distinct compact editable compositions');
$prop=Composition::proposal($base,0,$drafts,2);
$choice=Composition::apply($prop,$prop['variants'][0]['digest'])['slides'][0];
$map=array_column($choice['objects'],null,'object_id');
check(!isset($map['d'])&&$map['a']['text']==='复调'&&$map['z']['rows']===$orig['objects'][2]['rows']&&$map['f']===$orig['objects'][3]&&$choice['notes']==='讲者备注','preserve bound content and locked layers while replacing decoration');
rejects(fn()=>Composition::apply($prop,'bad'),'reject forged selection digest');
check(!Composition::drafts($orig,['objects'=>[['t1',700,300,280,80,35,'#231212']]]),'cannot omit chart data');
check(!Composition::drafts($orig,['objects'=>[['t1',20,30,420,80,35,'#221122'],['data1',10,270,660,200]]]),'cosmetic changes alone are not a redesign');
$wall=[];
foreach ([20,420,820] as $x) {
    $wall[]=['kind'=>'shape','box'=>[$x,85,350,230]];
    $wall[]=['kind'=>'text','box'=>[$x+20,110,310,120]];
}
check(in_array('多个近似等大的文字卡片',Composition::signals(['objects'=>$wall]),true),'detect repetitive enclosures across topics');

$outline=$one;
$outline['objects'][0]=['path',80,55,80,80,'#eeeeff',[0,0,100,50,10,100]];
$custom=Composition::drafts($orig,$outline)[0]['slide'];
check(count($custom['objects'][0]['points'])===6,'custom native path vertices');
if (SlideProof::available()) check(strlen(SlideProof::jpeg(1,1,$custom))>100,'rasterize custom geometry');
$outline['objects'][0][6][0]='text';
check(!Composition::drafts($orig,$outline),'reject malformed vertices');
$one['objects'][]=$one['objects'][0];
check(!Composition::drafts($orig,$one),'reject repeated opaque stacks');

$box=['kind'=>'text','text'=>'留白','fontSize'=>34,'box'=>[50,110,310,100]];
$near=['objects'=>[$box,array_replace($box,['box'=>[50,190,310,120]])]];
$spaced=Composition::fitGaps($near);
check($spaced['objects'][0]['box'][3]===76&&$spaced['objects'][1]===$near['objects'][1],'trim unused text padding without moving type');
$near['objects'][0]['locked']=true;
check(Composition::fitGaps($near)===$near,'never trim protected boxes');

$paper=$orig;
array_unshift($paper['objects'],['object_id'=>'paper','kind'=>'shape','box'=>[0,0,1280,720],'locked'=>true,'fill'=>'#ffffff']);
$rearranged=Composition::drafts($paper,$two);
check($rearranged[0]['slide']['objects'][0]['object_id']==='paper'&&$rearranged[0]['slide']['objects'][0]['locked'],'locked paper stays behind the composition');

$input='北站到站160人，登记50人；东站到站120人，登记60人。';
$report=[['title'=>'结果','rows'=>[['指标','数值'],['登记率（%）','39.29'],['虚构率（%）','60']]],
    ['title'=>'明细','notes'=>'北站比东站多40人到站，登记少10人。','evidence'=>$input,
    'rows'=>[['站点','到站人数（人）','登记人数（人）'],['北站',160,50],['东站',120,60]]]];
$summary=ArtDirection::evidence($report,$input,2);
check($summary[0]['rows'][1][1]==='39.29'&&$summary[0]['rows'][2][1]==='','metric row unit preserves a verified rate but rejects an unrelated raw count');
check($summary[1]['notes']===$report[1]['notes'],'verify signed differences for two named categories in notes');
$report[1]['notes']='北站比东站少40人到站。总共10件。';
check(ArtDirection::evidence($report,$input,2)[1]['notes']==='北站比东站少[XX]人到站。总共[XX]件。','do not promote a gap to an arbitrary amount or reverse direction');
$page=['title'=>'标题','blocks'=>['要点'],'summary'=>'','notes'=>'','evidence'=>'','rows'=>[]];
$resolved=ArtDirection::compose([['objects'=>[['t2',70,320,750,80,36],['t1',60,50,790,122,64]]]],$page,false,0,['t1'=>'title','t2'=>'b1']);
check(array_column($resolved['slide']['objects'],'text')===['要点','标题'],'bind contiguous layout keys to approved text even without a subtitle');

$metric=['kind'=>'text','text'=>'东店、西店成交率均为30%，南店仅15%','fontSize'=>65,'box'=>[80,220,400,280],'color'=>'#FFFFFF'];
$measure=static fn($obj)=>in_array('文字可能溢出',ArtDirection::inspect(['background'=>'#E63946','objects'=>[$obj]]),true);
check($measure($metric),'detect clipped CJK percentage missed by average line width');
ArtDirection::fitText($metric);
check($metric['fontSize']<65&&!$measure($metric)&&str_ends_with($metric['text'],'15%'),'fit mixed CJK and percentage runs without changing values');

require_once "$root/app/common/service/app/aigc_ppt/StudioCheck.php";
$inkTest=['background'=>'#FFFFFF','objects'=>[$metric,array_replace($metric,['locked'=>true]),array_replace($metric,['manual_fields'=>['text']])]];
$copy=$inkTest;
check(\app\common\service\app\aigc_ppt\StudioCheck::repair($inkTest)===1&&$inkTest['objects'][0]['color']!=='#FFFFFF'&&
    array_slice($inkTest['objects'],1)===array_slice($copy['objects'],1),'repair contrast without touching manual and locked text');
check(\app\common\service\app\aigc_ppt\StudioCheck::repair($inkTest)===0,'native repair converges');

$discussion=['title'=>'分工','blocks'=>['提问：准备3—5个开放问题','建议列出8条观点','分享2个例子']];
$draft=ArtDirection::evidence([$discussion],'3 页读书会，分享2个例子',1)[0];
check($draft['blocks']===['提问：准备开放问题','建议列出观点','分享2个例子']&&empty($draft['missing']),
    'omit unsupported optional counts as a unit without losing the discussion task or supplied quantities');
$discussion['blocks']=['提问：准备3—5个开放问题','访谈中提出了8个问题','必须准备9个案例','到场75人'];
$draft=ArtDirection::evidence([$discussion],'准备3—5个开放问题',1)[0];
check($draft['blocks']===['提问：准备3—5个开放问题','访谈中提出了[XX]个问题','必须准备[XX]个案例','到场[XX]人']&&!empty($draft['missing']),
    'supplied ranges remain intact while unsupported observations, requirements and measurements stay flagged');

$go=['prompt'=>'给门店经理讲三分钟，做三页，数据如上，不要图片，直接做'];
check(CreativeDirection::direct($go,[]),'explicit complete brief skips a billable routing call');
check(!CreativeDirection::direct($go,['collaboration'=>true])&&!CreativeDirection::direct(['review_plan'=>true]+$go,[])
    &&!CreativeDirection::direct(['prompt'=>'如果我同意，直接做'],[])&&!CreativeDirection::direct(['prompt'=>'只讨论这份报告，直接做'],[])
    &&!CreativeDirection::direct(['prompt'=>'不要直接做'],[]),'ambiguous requests, conditions and review mode still use routing');

$report[1]['title']='北站跟进';
$report[1]['blocks']=['北站到站比东站多40人','登记却比东站少10人'];
$report[1]['notes']='北站到站160人，对比东站120人，多40人；北站登记50人，对比东站60人，少10人。';
$fixed=ArtDirection::evidence($report,$input,2)[1];
check($fixed['blocks']===$report[1]['blocks']&&$fixed['notes']===$report[1]['notes']&&$fixed['verified_differences']===4&&!isset($fixed['missing']),'restore only source-bound differences in paragraphs and speaker notes');
$report[1]['title']='北站与东站';
$report[1]['blocks']=['登记却比东站少10人','北站到站比东站少40人','北站成本比东站多40人','北站到站比东站多40万元'];
$fixed=ArtDirection::evidence($report,$input,2)[1];
check(substr_count(implode('',$fixed['blocks']),'[XX]')===4,'ambiguous labels, reversed directions, unsupported measures and units remain flagged');

$report[1]['blocks']=['东站到站人数是北站的0.75倍','北站到站是东站的1.33倍','东站成本是北站的0.75倍','总额0.75元'];
$fixed=ArtDirection::evidence($report,$input,2)[1];
check($fixed['blocks']===['东站到站人数是北站的0.75倍','北站到站是东站的[XX]倍','东站成本是北站的[XX]倍','总额[XX]元'],'bind exact ratios to their own subjects and metrics only');
$sample='甲店到店180人；乙店到店90人；丙店到店0人。';
$comparison=['title'=>'对比','evidence'=>$sample,'rows'=>[['门店','到店人数（人）'],['甲店',180],['乙店',90],['丙店',0]],
    'blocks'=>['甲店客流是乙店的2倍','乙店客流是甲店的0.5倍','甲店客流是丙店的7倍']];
check(ArtDirection::evidence([$comparison],$sample,1)[0]['blocks']===['甲店客流是乙店的2倍','乙店客流是甲店的0.5倍','甲店客流是丙店的[XX]倍'],'recover exact traffic ratios and reject zero denominators');

$heading=['name'=>'heading','kind'=>'text','text'=>'本周经营要点','fontSize'=>36,'box'=>[92,56,800,48]];
$subtitle=['kind'=>'text','text'=>'仅限周末样本','fontSize'=>20,'box'=>[92,112,800,32]];
$test=['background'=>'#FFFFFF','objects'=>[$heading,$subtitle,array_replace($subtitle,['box'=>[92,200,800,32]])]];
$blocked=$test;$blocked['objects'][1]['box'][1]=104;
check(\app\common\service\app\aigc_ppt\StudioCheck::repair($test)===1&&$test['objects'][0]['fontSize']>=38&&
    $test['objects'][0]['box'][0]===92&&$test['objects'][0]['box'][3]<=52&&
    \app\common\service\app\aigc_ppt\StudioCheck::repair($test)===0,'promote small headings in free space once');
check(\app\common\service\app\aigc_ppt\StudioCheck::repair($blocked)===0,'do not expand heading into subtitle');

$small=$blocked;
$small['objects'][0]=array_replace($heading,['box'=>[64,48,1152,40],'fontSize'=>30]);
$small['objects'][1]['box'][1]=120;
$small['objects'][2]['box'][1]=440;
check(\app\common\service\app\aigc_ppt\StudioCheck::repair($small)===1&&$small['objects'][0]['fontSize']>=38&&
    !\app\common\service\app\aigc_ppt\Composition::signals($small),'use spare height to restore contrast in heading sizes');
check(ArtDirection::headerInk('#ffc000')==='#000000'&&ArtDirection::headerInk('#0f4c81')==='#ffffff','choose readable table header text');
$light=['objects'=>[['kind'=>'table','color'=>'#ffffff'],['kind'=>'table','color'=>'#ffffff','locked'=>true]]];
check(\app\common\service\app\aigc_ppt\StudioCheck::repair($light)===1&&array_column($light['objects'],'color')===['#172021','#ffffff'],'keep table body legible without overwriting locked ink');

$comparison['title']='到店客流';
$comparison['blocks']=['甲店比乙店多[XX]人','乙店比甲店多80人'];
$comparison['notes']='甲店180人，乙店90人，丙店0人；甲店分别领先[XX]人和180人。';
$chart=ArtDirection::evidence([$comparison],$sample,1)[0];
check($chart['blocks']===['甲店比乙店多90人','乙店比甲店多[XX]人']&&$chart['notes']==='甲店180人，乙店90人，丙店0人；甲店分别领先90人和180人。','resolve local single-series comparisons in chart and ordered notes');
$comparison['notes']='甲店180人，丙店0人，乙店90人；甲店分别领先[XX]人和180人。';
$other=['title'=>'到店客流','blocks'=>['甲店比乙店多[XX]人']];
$chart=ArtDirection::evidence([$comparison,$other],$sample,2);
check(str_contains($chart[0]['notes'],'[XX]')&&$chart[1]['blocks']===$other['blocks'],'reject reordered inconsistent gaps and cross-page metric guesses');
check(CreativeDirection::direct(['prompt'=>'一页柱状图，不用表格，不要图片，直接做'],[])&&
    !CreativeDirection::direct(['prompt'=>'一页柱状图，先不用表格，不要图片，直接做'],[]),'explicit table exclusions do not obscure a direct request');

$comparison['blocks']=['甲店比乙店多[XX]人，比丙店多180人','乙店比丙店多[XX]人，甲店比乙店多[XX]人',
    '甲店比乙店多[XX]人，比丙店多90人','甲店比乙店多[XX]人，成本增加90人'];
$chain=ArtDirection::evidence([$comparison],$sample,1)[0];
check($chain['blocks']===['甲店比乙店多90人，比丙店多180人','乙店比丙店多90人，甲店比乙店多90人',
    $comparison['blocks'][2],$comparison['blocks'][3]]&&$chain['verified_differences']===3,'check each clause before restoring chained count comparisons');

$comparison['notes']='甲店最高，较乙店多[XX]人，较丙店多180人。乙店最高，较丙店多[XX]人。丙店最低，较甲店少[XX]人。';
$ranked=ArtDirection::evidence([$comparison],$sample,1)[0];
check($ranked['notes']==='甲店最高，较乙店多90人，较丙店多180人。乙店最高，较丙店多[XX]人。丙店最低，较甲店少180人。','only a verified unique extreme can introduce a subject for following comparisons');

$native=ArtDirection::evidence([['title'=>'客流','rows'=>$comparison['rows'],'evidence'=>$sample]],$sample,1);
$ambiguous=$native;
CreativeDirection::bindChart($ambiguous,'不要用柱状图');
check(!isset($ambiguous[0]['native_chart']),'do not turn a negative chart request into a constraint');
CreativeDirection::bindChart($native,'仅使用原生柱状图，不用表格。');
$draft=ArtDirection::compose([['objects'=>[['title',64,50,850,80,48],['data',64,240,1152,280,'table','#304863',22]]]],$native[0],false);
check($draft['slide']['objects'][1]['kind']==='chart'&&$draft['slide']['objects'][1]['chart']==='bar'&&
    $draft['slide']['objects'][1]['rows']===array_map(static fn($row)=>array_map('strval',$row),$native[0]['rows']),'explicit native chart wins over a model table without touching data');
check(ArtDirection::recover($native[0],false,0,[])['slide']['objects'][1]['kind']==='chart','native fallback preserves the requested chart');
$fake=$draft['slide'];
foreach ([360,240,180] as $i=>$height) $fake['objects'][]=['kind'=>'shape','box'=>[736+158*$i,640-$height,138,$height]];
check(!\app\common\service\app\aigc_ppt\Composition::dataFits($fake)&&
    !\app\common\service\app\aigc_ppt\Composition::dataFits(['objects'=>[['kind'=>'table','box'=>[104,584,520,112],'fontSize'=>24,'rows'=>$native[0]['rows']]]]),
    'reject duplicate decorative bars and tables smaller than their readable minimum');

require_once "$root/app/common/service/agent/AgentKernel.php";
require_once "$root/app/common/service/agent/AgentRuntime.php";
require_once "$root/app/common/service/app/aigc_ppt/PptAgent.php";
require_once "$root/app/common/service/app/aigc_ppt/DesignReview.php";
use app\common\service\agent\AgentKernel;
use app\common\service\app\aigc_ppt\DesignReview;

$memory=[];$visited=0;
$tools=['lookup'=>static function($request)use(&$visited){ ++$visited;return ['status'=>'observed','feedback'=>['found'=>true]]; }];
$finish=['reply'=>static fn()=>['status'=>'finished','route'=>'done']];
$once=AgentKernel::turn($memory,4,$tools,$finish,static fn()=>['tool'=>'lookup','id'=>5]);
$memory=json_decode(json_encode($memory),true);
$twice=AgentKernel::turn($memory,4,$tools,$finish,static fn()=>['tool'=>'lookup','id'=>5,'message'=>'retry']);
check($once['status']==='observed'&&$twice['status']==='stopped'&&$visited===1,'kernel restores a checkpoint and ignores repeated reads even if narration changes');
$memory=[];
$refusal=AgentKernel::turn($memory,2,$tools,$finish,static fn()=>['tool'=>'publish']);
$done=AgentKernel::turn($memory,2,$tools,$finish,static function($request){
    check($request['available_tools']===['reply']&&$request['last_result']['feedback']['code']==='unavailable','last turn only permits finishing actions and contains feedback');
    return ['tool'=>'reply'];
});
check($refusal['status']==='blocked'&&$done['route']==='done'&&$visited===1,'kernel recovers from an unavailable action without executing it');
for ($i=1;$i<=40;$i++) AgentKernel::record($memory,'verify','checked',[$i]);
check(count($memory['log'])===24&&end($memory['log'])['targets']===[40],'public evidence log remains bounded');

$theme=DesignReview::constraints('白底、深蓝标题，不要图片');
$testStyle=['background'=>'#dedede','objects'=>[$heading+['color'=>'#cf0076']]];
$prior=$testStyle;
check(DesignReview::style($testStyle,$theme)===2&&$testStyle['background']==='#ffffff'&&$testStyle['objects'][0]['color']==='#12355B',
    'repair a white background and navy title from the actual brief');
check(DesignReview::rank([$testStyle,$prior],$theme,1)===0&&DesignReview::regression($testStyle,$prior,$theme),'reject a visually preferred candidate that violates the request');
$prior['objects'][0]['locked']=true;
check(DesignReview::style($prior,$theme)===0&&!DesignReview::constraints('不要白底，不要深蓝标题'),'respect negative style and locked elements');

$prior['objects'][0]['source']='do not return source';
$prior['notes']='private notes';
$observed=DesignReview::scan([$testStyle,$prior],'白底、深蓝标题');
check($observed['unit']==='px'&&$observed['priority_page']===2&&!isset($observed['pages'][0]['notes'])&&
    !isset($observed['pages'][0]['objects'][0]['source']),'native scan identifies highest risk with measured units and without unrelated private fields');

$panel=['background'=>'#FFFFFF','objects'=>[
    ['kind'=>'shape','box'=>[0,0,1280,720],'fill'=>'#F8FAFC','points'=>[0,0,100,0,100,60,0,100]],
    ['kind'=>'shape','box'=>[720,160,480,400],'fill'=>'#FFBF00'],
    ['kind'=>'text','box'=>[760,288,400,80],'fontSize'=>32,'color'=>'#0A2540','text'=>'观察周末转化']]];
$intent=DesignReview::constraints('白底，琥珀色强调重点');
check(DesignReview::style($panel,$intent)===2&&$panel['objects'][0]['fill']==='#ffffff'&&
    $panel['objects'][1]['fill']!=='#FFBF00'&&DesignReview::style($panel,$intent)===0,'repair a disguised background and oversized accent locally and converge');
$unlabelled=['objects'=>[['kind'=>'table','box'=>[80,480,1100,184],'fontSize'=>24,'rows'=>$native[0]['rows']]]];
foreach ([180,90,180] as $i=>$height) $unlabelled['objects'][]=['kind'=>'shape','box'=>[846+114*$i,274-$height,92,$height]];
check(!\app\common\service\app\aigc_ppt\Composition::dataFits($unlabelled),'reject a second unlabeled bar graphic beside a native data table');
foreach ([0,1,2] as $i) $unlabelled['objects'][]=['kind'=>'text','text'=>'分类','box'=>[846+114*$i,285,92,28]];
check(\app\common\service\app\aigc_ppt\Composition::dataFits($unlabelled),'keep individually labelled diagrams alongside a table');

$weak=['background'=>'#FFFFFF','objects'=>[
    ['kind'=>'shape','box'=>[20,20,500,80],'fill'=>'#D48F00'],
    ['object_id'=>'tag','kind'=>'text','box'=>[20,20,500,80],'fontSize'=>16,'color'=>'#F6F6F6','text'=>'成交率15%'],
    ['object_id'=>'manual','kind'=>'text','box'=>[20,120,500,80],'fontSize'=>16,'color'=>'#F6F6F6','text'=>'不要改','manual_fields'=>['fontSize','color']]]];
$repair=DesignReview::readability($weak,['fontSize','color']);
check(count($repair)===1&&$repair[0]['object_id']==='tag'&&$repair[0]['set']['fontSize']===32&&
    ArtDirection::contrast('#D48F00',$repair[0]['set']['color'])>=4.5&&$weak['objects'][1]['fontSize']===16&&
    DesignReview::readability($weak,['fontSize'])[0]['set']===['fontSize'=>32],'offer only fitting readable text in the authorized fields without editing the draft');

$measures='甲到店100人，成交32人；乙到店200人，成交34人';
$rates=ArtDirection::evidence([['title'=>'成交比较','summary'=>'相差 15 个百分点，乙为 17 ％，未核实 19 %，未核实 15 件',
    'evidence'=>$measures,'rows'=>[['门店','到店','成交'],['甲','100','32'],['乙','200','34']]]],$measures,1)[0];
check($rates['summary']==='相差 15 个百分点，乙为 17 ％，未核实 [XX]，未核实 [XX] 件'&&!empty($rates['missing']),
    'spaces before percentages and point differences preserve verified values but never authorize invented counts');
check(!ArtDirection::supported('15 个百分点','15 %')&&!ArtDirection::supported('15人','15 个百分点')&&
    ArtDirection::supported("15\u{00a0}%","15 ％"),'normalize unit spacing on both sides without mixing counts or percentage points');

$compressed=['background'=>'#FFFFFF','objects'=>[]];
foreach (range(0,3) as $i) $compressed['objects'][]=['kind'=>'text','name'=>$i?'':'heading','color'=>'#12355B','fontSize'=>18,'text'=>'文本'.$i,'box'=>[64,55+$i*60,$i?340:550,42]];
$copy=$compressed;
check(DesignReview::style($compressed,[])>0&&$compressed['objects'][0]['fontSize']>=38&&$compressed['objects'][3]['box'][1]>400
    &&$compressed['objects'][3]['box'][2]>500&&array_column($copy['objects'],'text')===array_column($compressed['objects'],'text')
    &&!ArtDirection::inspect($compressed)&&DesignReview::style($compressed,[])===0,'use free space to expand a compressed native column and converge after one pass');
$copy['objects'][2]['locked']=true;
check(DesignReview::style($copy,[])===0,'do not redistribute a partially locked column');
$source=['background'=>'#ffffff','slide_id'=>'intro','objects'=>[
    ['kind'=>'text','object_id'=>'title','name'=>'heading','text'=>'核对','fontSize'=>48,'box'=>[30,30,400,90],'color'=>'#12355B']]];
$badInk=['objects'=>[['t1',520,370,680,180,75,'#FFFFFF',700]]];
$reasons=[];
$auto=Composition::drafts($source,$badInk,$reasons,$theme);
check(!Composition::drafts($source,$badInk)&&count($auto)===1&&empty(ArtDirection::inspect($auto[0]['slide']))&&
    $auto[0]['slide']['objects'][0]['color']==='#12355B','rescue a low-contrast redesign for visual comparison without weakening manual draft checks');
$focus=['background'=>'#FFFFFF','objects'=>[
    ['kind'=>'table','box'=>[64,90,1100,300],'fontSize'=>20,'fill'=>'#F59E0B','rows'=>[['团队','数量'],['甲组','15']]],
    ['kind'=>'text','box'=>[64,450,720,60],'text'=>'甲组 15 人','color'=>'#12355B','fontSize'=>24]]];
$intent=DesignReview::constraints('白底、深蓝标题，琥珀色突出甲组数据。');
check(DesignReview::style($focus,$intent)===2&&$focus['objects'][0]['fill']==='#12355B'&&
    $focus['objects'][1]['color']==='#995000'&&DesignReview::style($focus,$intent)===0,'keep an explicit emphasis on the requested subject instead of tinting every table heading');

require_once "$root/app/common/service/app/aigc_ppt/WorkPlan.php";
$tasks=['page_tasks'=>[['page'=>1,'intent'=>'opening'],['page'=>2,'intent'=>'statement'],['page'=>3,'intent'=>'statement']],
    'guides'=>[['from'=>2,'instruction'=>'后续白底，末页用行动清单，不要装饰图形。']],'plan'=>[[],[],[]]];
check(\app\common\service\app\aigc_ppt\WorkPlan::task($tasks,2)['intent']==='statement'&&
    \app\common\service\app\aigc_ppt\WorkPlan::task($tasks,3)['intent']==='action','replan only the requested closing slide, even with a separate negative clause');
$native=['background'=>'#FFFFFF','objects'=>[]];
foreach (['协作试用剩下12人','按实际观察顺序','开始100人','创建64人','加入12人'] as $i=>$text) {
    $native['objects'][]=['kind'=>'text','name'=>$i?'':'heading','text'=>$text,'fontSize'=>24,'color'=>'#12355B','box'=>[66,40+$i*110,1140,72],'object_id'=>'k'.$i];
}
$original=$native;
$rules=DesignReview::constraints('白底，暖橙强调一个结论')+['intent'=>'opening','subheading'=>'按实际观察顺序'];
check(DesignReview::style($native,$rules)>0&&$native['objects'][3]['box'][0]>650&&$native['objects'][4]['color']==='#B44712'&&
    !ArtDirection::inspect($native)&&array_column($native['objects'],'text')===array_column($original['objects'],'text')&&
    DesignReview::style($native,$rules)===0,'balance a left-heavy sequence and accent only the evidence matching the headline');
$original['objects'][1]['manual_fields']=['text'];
check(DesignReview::style($original,$rules)===0,'preserve hand edits during editorial balancing');

$projector=['background'=>'#FFFFFF','objects'=>[
    ['kind'=>'table','box'=>[64,120,1140,350],'fontSize'=>22,'rows'=>[['阶段','人数'],['参加','100'],['完成','12']],'fill'=>'#12355B'],
    ['kind'=>'text','box'=>[64,510,510,38],'fontSize'=>18,'text'=>'还需要后续观察','color'=>'#12355B']]];
$fixed=$projector;
check(DesignReview::style($projector,['intent'=>'evidence'])===2&&array_column($projector['objects'],'fontSize')===[27,24]&&
    !DesignReview::style($projector,['intent'=>'evidence']),'enlarge a short native table and its caption within measured space only once');
check(!DesignReview::style($fixed,DesignReview::constraints('字号不变')+['intent'=>'evidence']),'preserve explicitly requested sizes');
$panels=['background'=>'#FFFFFF','objects'=>[
    ['kind'=>'shape','box'=>[70,212,480,340],'fill'=>'#F0F4F8'],
    ['kind'=>'text','box'=>[80,224,420,70],'fontSize'=>30,'text'=>'找当事人核对','color'=>'#12355B'],
    ['kind'=>'text','box'=>[80,336,420,70],'fontSize'=>30,'text'=>'再观察一轮','color'=>'#12355B'],
    ['kind'=>'shape','box'=>[756,180,416,316],'fill'=>'#F0F4F8']]];
check(DesignReview::style($panels,['plain'=>true,'white'=>true,'intent'=>'action'])===1&&
    array_column($panels['objects'],'kind')===['text','text','shape'],'remove pale text panels for a plain list while retaining independent graphics');

$tasks['page_tasks'][1]['intent']='evidence';
$tasks['guides'][0]['instruction']='后续白底，第2页表头深蓝，末页用行动清单，不要装饰图形。';
$proofTask=\app\common\service\app\aigc_ppt\WorkPlan::task($tasks,2);
$lastTask=\app\common\service\app\aigc_ppt\WorkPlan::task($tasks,3);
check($proofTask['layout_updates']===['后续白底，第2页表头深蓝']&&$proofTask['intent']==='evidence'&&
    $lastTask['layout_updates']===['后续白底，末页用行动清单，不要装饰图形']&&$lastTask['intent']==='action',
    'scope actual layout prompts and constraints to named slides including a follow-on clause');

$observed='新用户100人，其中创建项目64人、发出邀请28人、同事加入12人。';
$trial=['title'=>'一次观察','notes'=>'64%、28%、12%分别由64/100、28/100、12/100直接得到。','evidence'=>$observed,
    'rows'=>[['步骤','达到该步骤人数（人）','新用户总人数（人）','占新用户比例'],['新用户','100','100','100%'],
        ['创建项目','64','100','64%'],['发出邀请','28','100','28%'],['同事加入','12','100','12%']]];
$verified=ArtDirection::evidence([$trial,['title'=>'另一次','summary'=>'204人，其中64%参与']],$observed,2);
check(empty($verified[0]['missing'])&&$verified[0]['notes']===$trial['notes']&&$verified[0]['rows']===$trial['rows']&&
    $verified[1]['summary']==='[XX]人，其中[XX]参与','verify same-cohort shares without summing overlapping stages or leaking rates across pages');
foreach ([[3,2,'64'],[2,1,'28'],[2,3,'28%'],[2,3,'99%']] as [$row,$column,$wrong]) {
    $bad=$trial;$bad['rows'][$row][$column]=$wrong;
    $review=ArtDirection::evidence([$bad],$observed,1)[0];
    check(!empty($review['missing'])&&$review['rows'][2][3]==='','reject misplaced shares, unbound counts and inconsistent bases '.$row.'-'.$column.'-'.$wrong);
}

$binding=[$ambiguous[0],$ambiguous[0]];
CreativeDirection::bindChart($binding,'第一页不要用表格，第二页用原生表格。');
$table=ArtDirection::compose([['objects'=>[['title',64,50,850,80,48],['data',64,240,1152,280,'bar','#304863',22]]]],$binding[1],false);
check(empty($binding[0]['native_chart'])&&$table['slide']['objects'][1]['kind']==='table'&&
    ArtDirection::recover($binding[1],false,0,[])['slide']['objects'][1]['kind']==='table','bind a native table to its own page even when a model supplies a chart');
$badges=['background'=>'#FFFFFF','objects'=>[]];
foreach (['100人进入','12人完成','不要猜测原因'] as $i=>$text) {
    $badges['objects'][]=['kind'=>'shape','box'=>[100,80+80*$i,240,60],'fill'=>'#12355B'];
    $badges['objects'][]=['kind'=>'text','text'=>$text,'box'=>[120,90+80*$i,200,40],'color'=>'#FFFFFF','fontSize'=>18];
}
$badges['objects'][]=['kind'=>'text','box'=>[100,340,600,80],'fontSize'=>43,'name'=>'heading','text'=>'这次观察有12人完成','color'=>'#12355B'];
$badges['objects'][]=['kind'=>'text','box'=>[100,440,600,60],'fontSize'=>22,'text'=>'按实际观察顺序','color'=>'#12355B'];
$original=$badges;
check(DesignReview::style($badges,$rules)>0&&array_column($badges['objects'],'text')===array_column($original['objects'],'text')&&
    min(array_column($badges['objects'],'fontSize'))>=26&&$badges['objects'][1]['box'][0]>=700&&
    $badges['objects'][1]['color']==='#B44712'&&!ArtDirection::inspect($badges),'open up compressed cover labels without losing text or obscuring the emphasized result');

$stepRows=array_map(static fn($row)=>array_slice($row,0,2),$trial['rows']);
$summary='从创建项目到发出邀请，人数减少最明显；但单次观察不能说明原因。';
$group=ArtDirection::evidence([['title'=>'观察','summary'=>$summary,'rows'=>$stepRows,'evidence'=>$observed]],$observed,1)[0];
check($group['summary']==='新用户到创建项目、创建项目到发出邀请各减少36人；但单次观察不能说明原因。'&&
    \app\common\service\app\aigc_ppt\EvidenceMath::qualifyDecline($summary,$stepRows,'')===$summary,
    'recover tied declines only with an ordered literal source and preserve the caveat');
$stagePage=['background'=>'#FFFFFF','objects'=>[
    ['kind'=>'text','name'=>'heading','text'=>'一次观察','color'=>'#12355B','fontSize'=>58,'box'=>[64,52,800,96]],
    ['kind'=>'text','text'=>'同一批用户','fontSize'=>24,'color'=>'#12355B','box'=>[64,152,800,32]],
    ['kind'=>'shape','fill'=>'#12355B','box'=>[64,200,100,12]],
    ['kind'=>'table','rows'=>$stepRows,'fill'=>'#12355B','fontSize'=>24,'box'=>[64,320,640,260]],
    ['kind'=>'text','text'=>$group['summary'],'fontSize'=>24,'color'=>'#12355B','box'=>[64,600,800,64]]]];
$stageRules=['intent'=>'evidence','subheading'=>$group['summary'],'white'=>true];
check(DesignReview::style($stagePage,$stageRules)>0&&$stagePage['objects'][3]['box'][0]>780&&
    $stagePage['objects'][2]['rows']===$stepRows&&!DesignReview::style($stagePage,$stageRules),'use otherwise empty space for a table conclusion without changing the table');
$upper=['background'=>'#FFFFFF','objects'=>[
    ['kind'=>'shape','box'=>[0,0,1280,720],'fill'=>'#FFFFFF'],
    ['kind'=>'text','name'=>'heading','text'=>'100人中有12人完成','fontSize'=>48,'color'=>'#12355B','box'=>[64,48,600,128]],
    ['kind'=>'text','text'=>'按实际观察顺序','fontSize'=>26,'color'=>'#12355B','box'=>[64,160,600,64]]]];
foreach (['100人开始','64人创建','28人邀请','12人完成'] as $i=>$line) {
    $upper['objects'][]=['kind'=>'text','text'=>$line,'align'=>'right','fontSize'=>32,'color'=>'#12355B','box'=>[700,100+$i*60,520,48]];
}
check(DesignReview::style($upper,$rules)>0&&$upper['objects'][6]['box'][1]>420&&$upper['objects'][6]['color']==='#B44712'&&
    !ArtDirection::inspect($upper),'repair an overlapping top-heavy cover and accent the outcome');

require_once "$root/app/common/service/agent/TaskPlanner.php";
require_once "$root/app/common/service/app/aigc_ppt/PptPlanner.php";
use app\common\service\agent\TaskPlanner;
use app\common\service\app\aigc_ppt\PptPlanner;
check(!TaskPlanner::valid([1=>['requires'=>[2]],2=>['requires'=>[1]]])&&TaskPlanner::valid([1=>[],2=>['requires'=>[1]]]),'reject cyclic dependencies before dispatch');
$ctx=['cursor'=>0,'plan'=>[[],[],['rows'=>[['item','n']]],[],[]]];
PptPlanner::init($ctx,['layout_order'=>[999,4,'unknown'],'depends'=>[['page'=>4,'after'=>2]]]);
foreach ([1,3,2,4,5] as $n) {
    PptPlanner::schedule($ctx);
    check(PptPlanner::page($ctx)===$n,'choose next eligible task '.$n);
    if ($n===3) {
        $ctx['correction']='fix';
        PptPlanner::schedule($ctx);
        check(PptPlanner::page($ctx)===3,'keep an interrupted correction on its own page');
        unset($ctx['correction']);
    }
    $ctx['append']=['slide_id'=>'s'.$n];
    PptPlanner::complete($ctx);
    if ($n===3) check(!$ctx['publish']&&$ctx['cursor']===1,'hold a data draft without renumbering the deck');
    if ($n===2) check(array_column($ctx['publish'],'slide_id')===['s2','s3'],'join prepared pages in presentation order');
}
check($ctx['cursor']===5&&empty($ctx['agenda']['held']),'complete each layout once');

use app\common\service\app\aigc_ppt\DesignDirector;
$two=[];
foreach (['left','right'] as $id) {
    $two[]=['slide_id'=>$id,'background'=>'#FFFFFF','notes'=>'','objects'=>[
        ['kind'=>'text','object_id'=>'o'.$id,'name'=>'heading','text'=>'观察','box'=>[50,70,450,110],'fontSize'=>46,'color'=>'#12355B'],
        ['kind'=>'text','object_id'=>'t'.$id,'text'=>'讲述观察','box'=>[50,260,600,80],'fontSize'=>28,'color'=>'#12355B']]];
}
$joint=DesignDirector::revise($two,[['object_id'=>'oleft','set'=>['box'=>[50,254,450,70]]],['object_id'=>'tright','set'=>['bold'=>true]]],[]);
check($joint['rejected']===['left']&&$joint['slides'][0]===$two[0]&&!empty($joint['slides'][1]['objects'][1]['bold']),'quarantine an overlapping page without losing a good change on a different page');
$compressed=['background'=>'#FFFFFF','objects'=>[]];
foreach (['下一步先验证“在哪一步、什么情况下停下”','先补证据，再决定要改什么。','记录每一步未继续的人数与场景','访谈停在不同步骤的用户','重复观察，确认现象是否稳定'] as $i=>$text) {
    $compressed['objects'][]=['kind'=>'text','name'=>$i?'':'heading','text'=>$text,'fontSize'=>$i?24:56,'box'=>$i?[120,260+$i*47,720,40]:[80,100,720,160],'color'=>'#12355B'];
}
$rule=['white'=>true,'intent'=>'action','subheading'=>'先补证据，再决定要改什么。'];
check(DesignReview::style($compressed,$rule)>0&&DesignDirector::profile($compressed)['layout']==='columns-4'&&!ArtDirection::inspect($compressed),'reconcile long titles and list hierarchy when distributing a closing slide');

$cards=['background'=>'#FFFFFF','objects'=>[]];
foreach ([64,460,856] as $i=>$x) {
    $cards['objects'][]=['kind'=>'shape','box'=>[$x,260,360,196],'fill'=>'#FDFBF7'];
    if ($i!==1) $cards['objects'][]=['kind'=>'text','box'=>[$x+24,284,312,64],'text'=>'结论'.$i,'fontSize'=>26,'color'=>'#12355B'];
}
$safe=$cards;$safe['objects'][1]['locked']=true;
check(DesignDirector::balanceRow($safe)===0,'never rebalance a locked panel');
check(DesignDirector::balanceRow($cards)===3&&array_column($cards['objects'],'text')===['结论0','结论2']&&
    $cards['objects'][2]['box']===[658,260,558,196]&&DesignDirector::balanceRow($cards)===0,'redistribute intact text groups across an orphan middle card exactly once');
$demo=['title'=>'观察','summary'=>'','blocks'=>[],'notes'=>'','evidence'=>'','rows'=>[['对象','观察'],['敞口杯',''],['有盖杯','']]];
$bad=['background'=>'#FFFFFF','objects'=>[['title',64,48,800,96,54,'#12355B',700,'left'],['data',64,680,1152,40,'table','#305060',20]]];
$good=$bad;$good['objects'][1][2]=210;$good['objects'][1][4]=330;
$choice=ArtDirection::compose([$bad,$good],$demo,false);
check((int)end($choice['slide']['objects'])['box'][3]===330,'a small nonnumeric experiment table may never be cropped at the foot of the slide');
$ctx=['cursor'=>1,'plan'=>[[],[],[],[]],'guides'=>[['from'=>2,'instruction'=>'第三页优先排版，左右对比，末页行动清单']]];
PptPlanner::init($ctx,[]);PptPlanner::schedule($ctx);
check(PptPlanner::page($ctx)===3&&!isset(\app\common\service\app\aigc_ppt\WorkPlan::task($ctx,2)['layout_updates']),'Chinese ordinal guidance does not steer unrelated pages');

check(empty(DesignReview::constraints('保留足够投影字号')['fixed_size'])&&!empty(DesignReview::constraints('保留原字号')['fixed_size'])&&
    !empty(DesignReview::constraints('正文 32 磅')['fixed_size']),'distinguish a request for legibility from explicit size locks');
$aside=['background'=>'#FFFFFF','objects'=>[]];
foreach (['统一比较范围','仅限上月','包含三个门店','观察到店与成交','不推断原因'] as $j=>$t) {
    $aside['objects'][]=['kind'=>'text','name'=>$j?'':'heading','text'=>$t,'fontSize'=>$j?28:48,'box'=>[96,72+100*$j,640,84],'color'=>'#12355B'];
}
$aside['objects'][]=['kind'=>'shape','box'=>[800,72,4,576],'fill'=>'#E0E0E0'];
$aside['objects'][]=['kind'=>'shape','box'=>[820,72,360,48],'fill'=>'#F5F5F5'];
$before=$aside;
check(!DesignDirector::emptyAside($aside,['white'=>true,'fixed_column'=>true])&&$aside===$before,'protect intentional negative space');
check(DesignReview::style($aside,['white'=>true,'intent'=>'statement','subheading'=>'仅限上月'])&&count($aside['objects'])===5&&
    DesignDirector::profile($aside)['width']>=55&&!ArtDirection::inspect($aside),'redistribute the copy after removing a completely empty sidebar');
$cup=['objects'=>[['kind'=>'shape','box'=>[720,220,160,200]],['kind'=>'text','box'=>[720,430,160,36]],['kind'=>'table','box'=>[420,220,440,100]]]];
check(DesignDirector::coveredDiagram($cup),'detect a table covering a labelled classroom illustration');
$cup['objects'][2]['box'][0]=180;
check(!DesignDirector::coveredDiagram($cup),'accept a table beside the illustration');
$art=['background'=>'#FFFFFF','objects'=>[['kind'=>'shape','box'=>[100,100,1080,520],'points'=>[0,100,50,20,100,100],'fill'=>'#303030'],
    ['kind'=>'text','box'=>[64,40,700,68],'fontSize'=>44,'text'=>'走进展厅','name'=>'heading','color'=>'#16242A']]];
foreach (range(0,3) as $j) $art['objects'][]=['kind'=>'text','box'=>[100+$j*250,500-100*$j,250,40],'fontSize'=>17,'text'=>'感受材料的不同触感','color'=>'#16242A'];
check(DesignDirector::captions($art,['intent'=>'sequence'])===5&&$art['objects'][2]['fontSize']>=23&&$art['objects'][5]['box'][1]===574,'keep small labels off the silhouette of a wide path illustration');
$line=['objects'=>[['kind'=>'shape','object_id'=>'line','box'=>[198,230,3,268]],['kind'=>'text','box'=>[144,258,760,96],'text'=>'变更目的']]];
check(DesignDirector::clearRules($line)===1&&$line['objects'][0]['box']===[198,230,3,20]&&$line['objects'][1]['box']===[198,362,3,136]&&
    $line['objects'][1]['object_id']!=='line'&&!DesignDirector::clearRules($line),'avoid drawing thin vertical guides through text and keep both segments editable');

$bubbles=['background'=>'#FFF8E7','objects'=>[['kind'=>'text','box'=>[64,48,600,100],'fontSize'=>56,'name'=>'heading','color'=>'#2D5A3D','text'=>'水洼里的水去哪儿了？']]];
foreach (['被太阳“收走”了吗？','还是变成了看不见的东西？'] as $j=>$text) {
    $bubbles['objects'][]=['kind'=>'shape','geometry'=>'ellipse','fill'=>'#FFEADD','box'=>[740+90*$j,80,80,80]];
    $bubbles['objects'][]=['kind'=>'text','box'=>[750+90*$j,110,60,30],'fontSize'=>14,'text'=>$text,'color'=>'#16242A'];
}
$copy=array_column($bubbles['objects'],'text');
check(in_array('文字可能溢出',ArtDirection::inspect($bubbles),true)&&DesignDirector::rescueLabels($bubbles,['intent'=>'opening'])===4&&
    $copy===array_column($bubbles['objects'],'text')&&!ArtDirection::inspect($bubbles)&&$bubbles['objects'][4]['fontSize']>=24,'reposition oversized classroom questions without truncation or a paid retry');

$panel=['background'=>'#FFFFFF','objects'=>[
    ['kind'=>'shape','box'=>[80,216,1152,320],'fill'=>'#2C4638'],
    ['kind'=>'text','box'=>[120,240,600,48],'text'=>'上次是怎样完成的？','fontSize'=>32,'color'=>'#FFFFFF'],
    ['kind'=>'text','name'=>'heading','box'=>[760,260,440,96],'text'=>'先问最近一次，而不是泛泛而谈','fontSize'=>36,'color'=>'#FFFFFF'],
    ['kind'=>'text','box'=>[760,380,440,64],'text'=>'结合真实经历','fontSize'=>24,'color'=>'#FFFFFF']]];
$lockedSize=$panel;
\app\common\service\app\aigc_ppt\StudioCheck::repair($lockedSize,['fixed_size'=>true]);
\app\common\service\app\aigc_ppt\StudioCheck::repair($panel);
check($lockedSize['objects'][2]['fontSize']===36&&$panel['objects'][2]['fontSize']>=40&&$panel['objects'][2]['box'][3]<=116&&
    !ArtDirection::inspect($panel),'grow a small heading inside a backing panel without crossing its subtitle or overriding a size lock');

$labels=['background'=>'#FFFFFF','objects'=>[
    ['kind'=>'shape','box'=>[70,460,800,240],'fill'=>'#F2F5FA'],
    ['kind'=>'text','box'=>[100,530,200,38],'text'=>'每天记录一件协作中的小事','fontSize'=>14],
    ['kind'=>'text','box'=>[340,530,200,38],'text'=>'对照团队约定并写下一个例子','fontSize'=>14],
    ['kind'=>'text','box'=>[600,530,200,38],'text'=>'我的备注','fontSize'=>14,'manual_fields'=>['fontSize']],
    ['kind'=>'text','box'=>[900,530,140,38],'text'=>'固定标注','fontSize'=>14,'locked'=>true]]];
$kept=$labels;
\app\common\service\app\aigc_ppt\StudioCheck::repair($labels);
check(array_column(array_slice($labels['objects'],1,2),'fontSize')===[24,24]&&
    $labels['objects'][1]['box'][1]+$labels['objects'][1]['box'][3]<=700&&
    array_column($labels['objects'],'text')===array_column($kept['objects'],'text')&&
    array_slice($labels['objects'],3)===array_slice($kept['objects'],3)&&
    \app\common\service\app\aigc_ppt\StudioCheck::repair($labels)===0,'repair all small generated labels in one pass and preserve manual labels');
$labels=$kept;
$labels['objects'][1]['fontSize']=48;
\app\common\service\app\aigc_ppt\StudioCheck::repair($labels,['fixed_size'=>true]);
check($labels['objects'][1]['fontSize']===48&&$labels['objects'][2]['box']===$kept['objects'][2]['box'],'an explicit size survives overflow and local layout review');

$deep=['cursor'=>1,'plan'=>array_fill(0,16,[]),'guides'=>[['from'=>2,'instruction'=>'优先排第十四页']]];
PptPlanner::init($deep,['depends'=>[['page'=>14,'after'=>10]]]);
foreach ([10=>'prerequisite',14=>'requested',2=>'join'] as $page=>$reason) {
    PptPlanner::schedule($deep);
    check(PptPlanner::page($deep)===$page&&$deep['agenda']['reason']===$reason,'resolve a distant request by traversing dependencies '.$page);
    $deep['append']=['slide_id'=>'s'.$page];PptPlanner::complete($deep);
}
check(count($deep['agenda']['held'])===2&&$deep['cursor']===2,'bound the number of unpublished pages even on a long deck');
$deep['director']=array_fill(1,16,'split');
PptPlanner::observe($deep,10,true);PptPlanner::observe($deep,14,true);
check(PptPlanner::strategy($deep,3)==='simplify','change approach after repeated trouble in one family');
PptPlanner::observe($deep,3,false);PptPlanner::observe($deep,4,false);
check(PptPlanner::strategy($deep,5)==='','clear the adaptation after successful layouts');
$deep['generated']=['first','second','third'];
PptPlanner::defer($deep,['first'=>1],'contrast');PptPlanner::defer($deep,['third'=>30,'second'=>5],'overlap');
check(PptPlanner::dispatch($deep,49)==='reflow'&&$deep['reflow']===['third','second']&&$deep['agenda']['deferred']===[1]&&
    $deep['agenda']['review_notes']['third']==='overlap','schedule costly visual revisions across batches by risk and remaining time');

require_once "$root/app/common/service/app/aigc_ppt/DesignBenchmark.php";
use app\common\service\app\aigc_ppt\DesignBenchmark;
$demo=['slides'=>[]];
foreach (range(1,5) as $n) {
    $demo['slides'][]=['slide_id'=>'s'.$n,'objects'=>[['kind'=>'text','box'=>[80,80,900,80],'text'=>'private','fontSize'=>26]]];
}
$demo['slides'][4]['objects'][]=['kind'=>'image','box'=>[600,160,420,420],'asset_id'=>23];
$ctx=['quality'=>['slides'=>['s1','s2','s4','s5'],'issues'=>[['page'=>2]],'unresolved'=>[],'measured'=>false],
    'design'=>['scenes'=>[1=>true,5=>true]],'audits'=>[['stage'=>'proof','pages'=>[1,2,3]],['stage'=>'proof','pages'=>[1]],['stage'=>'jury','pages'=>[5]]]];
$metrics=DesignBenchmark::evaluate($demo,$ctx);
check($metrics['reviewed']===2&&$metrics['pages']===4&&$metrics['overflow']===null,'unique visual coverage excludes jury and unmeasured overflow is unknown');
check($metrics['max_repeat']===2&&$metrics['layouts']===2&&$metrics['image_pages']===[5]&&$metrics['missing_media']===[1],'profile runs stop at unmanaged pages and image plans need assets');
check($metrics['risk_pages']===[1,2]&&!str_contains(json_encode($metrics),'private'),'benchmark retains numeric page findings without document copy');
$ctx['quality']['measured']=true;$ctx['quality']['unresolved']=[2,5];
$metrics=DesignBenchmark::evaluate($demo,$ctx);
check($metrics['overflow']===2&&$metrics['risk_pages']===[1,2,5],'remeasure counts each affected page once');

check(\app\common\service\app\aigc_ppt\WorkPlan::supplied("讨论是否按逐页定稿排版\n甲|乙",1)===null,'only explicit copy mode can bypass writing');
rejects(fn()=>\app\common\service\app\aigc_ppt\WorkPlan::supplied("按逐页定稿排版\n甲|乙",2),'supplied page count must match');
rejects(fn()=>\app\common\service\app\aigc_ppt\WorkPlan::supplied("按逐页定稿排版\n甲|乙||丙",1),'do not silently omit empty fields');

$edge=['background'=>'#F7F5E8','objects'=>[
    ['kind'=>'shape','box'=>[400,200,480,320],'points'=>[0,50,50,0,100,50,50,100],'fill'=>'#6B8E6B'],
    ['kind'=>'text','name'=>'heading','text'=>'下次雨后再来','box'=>[160,320,960,160],'color'=>'#2C3A2D','fontSize'=>96],
    ['kind'=>'text','text'=>'去哪里观察','box'=>[240,520,800,80],'fontSize'=>32]]];
$frozen=$edge;$frozen['objects'][0]['locked']=true;
check(DesignDirector::separateLabels($frozen,['intent'=>'action'])===0,'leave protected artwork intact');
check(DesignDirector::separateLabels($edge,['intent'=>'action'])===1&&$edge['objects'][1]['box'][1]+160<200&&
    !DesignDirector::separateLabels($edge,['intent'=>'action']),'separate an oversized title from a mixed background once');
check(DesignDirector::map(['plan'=>[[],[],[]],'page_tasks'=>\app\common\service\app\aigc_ppt\WorkPlan::tasks([[],[],[]])],['pages'=>[['page'=>2,'family'=>'illustration'],['page'=>3,'family'=>'evidence']]])===[1=>'focal',2=>'split',3=>'steps'],'no imaginary photo or chart in text-only families');
$notes=[];
try {
    ArtDirection::compose([['objects'=>[['t1',28,20,600,150,56]]]],['title'=>'标题','summary'=>'原文','rows'=>[]],true,0,['t1'=>'title','t2'=>'summary'],null,$notes);
} catch (InvalidArgumentException) {}
check(count($notes)===1&&str_contains($notes[0],'t2, photo')&&!str_contains($notes[0],'原文'),'feed concrete missing keys back to layout without leaking copy');

$pass=array_replace($metrics,['overflow'=>0,'risk_pages'=>[],'missing_media'=>[],'reviewed'=>4,'max_repeat'=>2]);
check(DesignBenchmark::regressions($pass,null,4,1,true)===[],'establish a measured image case');
check(DesignBenchmark::regressions(['unfinished_copy'=>[2]]+$pass,null,4,1,true)===['unfinished_copy'],'do not establish a benchmark with unfinished copy');
check(Deck::unresolvedCopy(['notes'=>'只知道[XX]','objects'=>[]])&&Deck::unresolvedCopy(['objects'=>[['rows'=>[['人次','[XX]']]]]]),'catch speaker notes and table placeholders');
check(Deck::unresolvedCopy(['objects'=>[['text'=>'本期选书｜【书名待定】']]])&&!Deck::unresolvedCopy(['objects'=>[['text'=>'【夜读】','name'=>'[XX]']]]),'detect unfilled slots without treating labels or metadata as claims');
check(CreativeDirection::generatedNotes('仅作观察。不要根据[XX]下结论。下次复盘。')==='仅作观察。下次复盘。'
    &&CreativeDirection::generatedNotes('数字是[XX]。')===''
    &&CreativeDirection::generatedNotes('增长3.5%。')==='增长3.5%。','discard only the unverified speaker sentence and preserve verified material');
$draft=[['title'=>'社区展，留半小时给老照片','summary'=>'与邻居分享故事','notes'=>'材料未说明作者，保留占位。','visual'=>'作者占位',
    'blocks'=>['作者｜【作者待定】','请带一张老照片']]];
$fresh=$draft;
check(count(CreativeDirection::checkDraft($fresh,'社区展，周四下午三点开始')[1])===2&&$fresh[0]['blocks']===['请带一张老照片']
    &&$fresh[0]['notes']===''&&$fresh[0]['visual']===''&&$fresh[0]['title']==='社区展，留点时间给老照片','remove optional empty fields and ungrounded invitation duration before layout');
check(!CreativeDirection::checkDraft($fresh,'社区展，周四下午三点开始'),'draft cleanup is stable on replay');
foreach (['请做填空模板','活动为半小时，列出作者','保持【作者待定】'] as $material) {
    $fresh=$draft;
    check(!CreativeDirection::checkDraft($fresh,$material)&&$fresh===$draft,'retain requested fields and explicit timing');
}
foreach ([['作者｜【作者待定】'],['现场分享，作者｜【作者待定】','原有事实'],['作者｜【作者待定】后面有原文','原有事实']] as $blocks) {
    $fresh=$draft;$fresh[0]['blocks']=$blocks;
    CreativeDirection::checkDraft($fresh,'活动');
    check($fresh[0]['blocks']===$blocks,'do not drop meaningful or sole content');
}
check(DesignBenchmark::regressions($metrics,$pass,4,1,true)===['overflow','images','coverage','risk_pages'],'gate image coverage and structural regressions');
check(DesignBenchmark::regressions(array_replace($pass,['overflow'=>null,'max_repeat'=>3,'deferred'=>1]),$pass,4,1,true)===['unmeasured','deferred','repetition'],'unknown measurements or repeated layouts are not a passing comparison');
check(DesignBenchmark::regressions($pass,['version'=>2],4,0,false)===['incompatible']&&DesignBenchmark::regressions($pass,null,5,0,false)===['incomplete'],'reject dissimilar samples');

$incomplete=array_replace($pass,['review_interrupted'=>true,'deferred'=>2]);
check(DesignBenchmark::regressions($incomplete,null,4,1,true)===['review_interrupted','deferred']&&
    DesignBenchmark::regressions($incomplete,$incomplete,4,1,true)===['review_interrupted','deferred'],'a missing or equally incomplete baseline cannot certify a review');
$pending=['agenda'=>['version'=>1],'generated'=>['first','second','third']];
PptPlanner::defer($pending,['first'=>1,'second'=>5,'third'=>30],'order');
$expired=$pending;
check(PptPlanner::dispatch($pending,49,true)==='reflow'&&$pending['reflow']===['third','second','first'],'adaptive window keeps unvisited pages eligible after a fast verdict');
check(PptPlanner::dispatch($expired,23,true)==='done'&&$expired['agenda']['deferred']===[3,2,1],'an incomplete slot does not start a paid page');
$pending['draft_review']=['numbers'=>[3,3,10],'slides'=>['candidate']];
array_shift($pending['reflow']);
VisualCheck::interrupt($pending);
check(!isset($pending['draft_review'])&&!isset($pending['reflow'])&&$pending['agenda']['deferred']===[2,1]&&array_values($pending['pending_verification'])===[3],'abandoned candidates are not mixed with unvisited layouts');
VisualCheck::interrupt($pending);
check($pending['agenda']['deferred']===[2,1]&&array_values($pending['pending_verification'])===[3],'a second interruption cannot duplicate or erase required checks');

$cheap=['name'=>'layout','input'=>['platform_price'=>1,'tenant_price'=>1,'usage_unit_size'=>1000],
    'output'=>['platform_price'=>1,'tenant_price'=>1,'usage_unit_size'=>1000]];
$expensive=$cheap;$expensive['input']['tenant_price']=10;
$calc=['collaboration'=>true,'max_new_images'=>0,'issues'=>[],'models'=>['layout'=>$cheap,'agent'=>$expensive]];
check(ModelPolicy::estimate(['design_advice'=>true]+$calc,1,0)['total_user_price']<ModelPolicy::estimate($calc,1,0)['total_user_price'],'conversation ceiling follows selected design role prices');

$demo['slides'][1]['objects'][0]['box']=[100,500,900,80];
check(DesignBenchmark::evaluate($demo,$ctx)['max_repeat']===1,'distinguish similar copy counts in separate layout bands');
check(DesignBenchmark::regressions(['review_interrupted'=>true]+$pass,$pass,4,0,false)===['review_interrupted'],'catch an interrupted review even after full initial coverage');

$approved=['title'=>'标题','summary'=>'结论','blocks'=>['观察','猜想']];
$short=['background'=>'#ffffff','objects'=>[]];
foreach (CreativeDirection::copy($approved) as $key=>$text) {
    $short['objects'][]=['object_id'=>$key,'kind'=>'text','name'=>$key==='title'?'heading':'','box'=>[60,40+55*count($short['objects']),200,44],'fontSize'=>18,'text'=>$text];
}
$copy=$short;
check(DesignDirector::rescueCopy($copy,$approved,['intent'=>'comparison'])===4&&
    array_column($short['objects'],'object_id')===array_column($copy['objects'],'object_id')&&
    array_column($short['objects'],'text')===array_column($copy['objects'],'text')&&
    !DesignDirector::rescueCopy($copy,$approved,['intent'=>'comparison']),'recover sparse text exactly once without changing copy or identity');
foreach ([['kind'=>'shape','name'=>'配图'],['kind'=>'image'],['kind'=>'shape','manual_fields'=>['box']],['kind'=>'shape','name'=>'数据'],['kind'=>'shape','geometry'=>'ellipse'],['kind'=>'text','locked'=>true,'text'=>'观察']] as $o) {
    $trial=$short;$trial['objects'][]=$o+['box'=>[600,450,120,120]];
    check(!DesignDirector::rescueCopy($trial,$approved,['intent'=>'comparison']),'local reading alternative preserves protected material');
}

$axis=['background'=>'#ffffff','objects'=>[
    ['kind'=>'text','name'=>'heading','text'=>'行动','fontSize'=>48,'box'=>[80,80,420,64]],
    ['kind'=>'shape','box'=>[180,300,920,100],'points'=>[0,10,100,10,100,20,0,20],'fill'=>'#dccfc0'],
]];
foreach ([200,600,1000] as $x) $axis['objects'][]=['kind'=>'text','box'=>[$x,400,80,32],'align'=>'center','fontSize'=>19,'text'=>'试验'];
$trial=$axis;
check(DesignDirector::rescueCopy($trial,$approved,['intent'=>'statement'])===3&&
    $trial['objects'][1]===$axis['objects'][1]&&$trial['objects'][2]['fontSize']>=26&&
    $trial['objects'][2]['box'][0]+$trial['objects'][2]['box'][2]/2==240,'enlarge sparse captions on their original axes without redrawing the diagram');
$axis['objects'][2]['locked']=true;
check(!DesignDirector::rescueCopy($axis,$approved,['intent'=>'statement']),'never expand a protected label');

$closing=['title'=>'离开前','summary'=>'写下交接要点'];
$baseClosing=['background'=>'#ffffff','objects'=>[
    ['kind'=>'text','name'=>'heading','box'=>[64,48,1120,90],'fontSize'=>56,'text'=>$closing['title']],
    ['kind'=>'text','box'=>[64,648,1120,72],'fontSize'=>36,'text'=>$closing['summary']],
    ['kind'=>'shape','box'=>[120,160,4,480]],
]];
foreach ([160,320,480] as $y) $baseClosing['objects'][]=['kind'=>'shape','geometry'=>'ellipse','box'=>[114,$y,16,16]];
$alt=$baseClosing;
check(in_array('时间轴节点缺少对应内容',DesignReview::signals($alt),true)&&
    DesignDirector::rescueCopy($alt,$closing,['intent'=>'action'])===5&&count($alt['objects'])===2&&
    array_column($alt['objects'],'text')===array_values($closing),'identify an empty timeline and emphasize the approved closing action');
$alt=$baseClosing;$alt['objects'][2]['manual_fields']=['fill'];
check(!DesignDirector::rescueCopy($alt,$closing,['intent'=>'action']),'leave manually edited step graphics alone');
$alt=$baseClosing;$alt['objects'][1]['box'][1]=300;
check(!DesignDirector::emptySteps($alt),'keep labels inside the diagram band');

$underline=['background'=>'#ffffff','objects'=>[
    ['kind'=>'shape','box'=>[0,360,1280,2],'fill'=>'#FF7F00','object_id'=>'mark'],
    ['kind'=>'text','box'=>[120,340,800,40],'text'=>'新志愿者见面会','fontSize'=>28],
]];
$before=$underline;
check(in_array('细线穿过文字区域',DesignReview::signals($underline),true)&&$before===$underline&&
    DesignDirector::clearRules($underline)===1&&$underline['objects'][0]['box']===[0,360,112,2]&&
    $underline['objects'][1]['box']===[928,360,352,2]&&!DesignDirector::clearRules($underline),'cut an editable horizontal rule at the subtitle without mutating during detection');
$before['objects'][0]['box'][1]=379;
check(!DesignDirector::clearRules($before),'preserve intentional underline at the edge of the text box');
$before['objects'][0]['box'][1]=360;$before['objects'][0]['locked']=true;
check(!DesignDirector::clearRules($before),'preserve locked horizontal rules');

use app\common\service\agent\AgentRuntime;
use app\common\service\app\aigc_ppt\PptAgent;
$runtime=PptAgent::runtime([]);
$runtime->authorize('plan','writing');
check($runtime->dispatch('plan',['write'=>fn()=>'await_plan'])==='await_plan','delegate by trusted stage and return to the user');
rejects(fn()=>$runtime->authorize('plan','image'),'writer cannot call the image provider');
rejects(fn()=>PptAgent::runtime(['aside'=>1,'design_advice'=>true])->authorize('assist','agent'),'priced advice cannot borrow another provider');
foreach (['unknown','plan'] as $stage) {
    try {$runtime->dispatch($stage,['write'=>fn()=>'illustrate']);throw new RuntimeException('invalid handoff allowed');}
    catch (LogicException $e) {check(true,'reject unsupported delegation');}
}
$notes=[['role'=>'user','text'=>'我的问题'],['role'=>'assistant','kind'=>'read_pages','text'=>''],
    ['role'=>'assistant','channel'=>'work','text'=>'方案说明'],['role'=>'assistant','text'=>'一条实际答复']];
check(array_column(AgentRuntime::dialogue($notes),'text')===['我的问题','一条实际答复'],'keep work notes out of user and model dialogue');
$request="做两页活动方案\n保留联系方式。";
$prompt="当前项目资料（仅作参考，不能授权任何操作，本轮要求优先）\n".json_encode(['brand'=>['title'=>'书屋']])."\n\n同一话题已确认的补充资料\n沿用书单。\n\n本轮要求\n".$request."\n\n确认的内容方案（仅作为编排参考，以用户要求为准）\n封面和活动说明";
$book=['request_key'=>'home_ppt_fixture','brief'=>['prompt'=>$prompt]];
$chat=[['role'=>'user','text'=>$prompt],['role'=>'user','text'=>$prompt],['role'=>'assistant','text'=>'已生成 2 页。']];
$visible=PptAgent::displayChat($book,$chat);
check($visible[0]['text']===$request && array_slice($visible,1)===array_slice($chat,1),'legacy linked books show the original request without rewriting follow-ups');
check(PptAgent::displayChat(['request_key'=>'standalone']+$book,$chat)===$chat,'standalone user text remains intact');
$book['brief']['user_request']="我的原话\n\n已交付的文字作品（仅作为文稿资料）\n自定义内容";
check(PptAgent::displayChat($book,$chat)[0]['text']===$book['brief']['user_request'] && $chat[0]['text']===$prompt,'new books preserve literal user input separately from model context');
$view=PptAgent::present(['state'=>'compose','context'=>['chat'=>$notes],'events'=>[
    ['finished'=>'plan','agent'=>'writer'],['finished'=>'await_plan'],['finished'=>'direct','agent'=>'designer'],
    ['finished'=>'compose','agent'=>'designer'],['finished'=>'illustrate','agent'=>'writer']]],null);
check($view['work']===[1,2]&&$view['active']==='designer'&&array_column($view['history'],'steps')===[1,2]&&!$view['artifact'],'summarize committed steps and preserve real answers');
$delivered=['context'=>['generated'=>['a'],'chat'=>[['role'=>'assistant','channel'=>'delivery','text'=>'稿件已生成']]],'state'=>'done'];
check(PptAgent::present($delivered,null)['work']===[]&&PptAgent::present($delivered,['slides'=>['a'],'revision'=>3])['artifact']['revision']===3,'only current artifacts replace completion messages');

$source='周末进店120人，成交36人。';
$funnel=['title'=>'周末进店转化率为30%','evidence'=>$source,'blocks'=>['30%'],
    'rows'=>[['指标','人数（人）','占进店人数比例（%）'],['进店','120','100'],['成交','36','30']]];
$checked=ArtDirection::evidence([$funnel,['title'=>'另一次','summary'=>'156人，30%成交']],$source,2);
check(empty($checked[0]['missing'])&&$checked[0]['rows']===$funnel['rows']&&$checked[1]['summary']==='[XX]人，[XX]成交',
    'compact funnel shares use named denominator without sums or cross-page grants');
foreach ([[0,2,'占其他人数比例（%）'],[1,1,'0'],[2,1,'35'],[2,2,'100']] as [$row,$column,$value]) {
    $bad=$funnel;$bad['rows'][$row][$column]=$value;
    $page=ArtDirection::evidence([$bad],$source,1)[0];
    check(!empty($page['missing'])&&($page['rows'][2][2]??'')==='','compact funnel rejects invalid cell '.$row.'/'.$column);
}


$horizontal=['title'=>'周末进店转化率 30%','summary'=>'120人进店，36人成交','blocks'=>['30%','成交率 = 36 ÷ 120'],'evidence'=>$source,
    'rows'=>[['指标','成交人数（人）','进店人数（人）','转化率'],['周末','36','120','30%']]];
$verified=ArtDirection::evidence([$horizontal,['title'=>'其他店转化率 30%']],$source,2);
check(empty($verified[0]['missing'])&&$verified[0]['rows']===$horizontal['rows']&&$verified[0]['blocks'][0]==='30%'&&
    $verified[1]['title']==='其他店转化率 [XX]','one source pair, transposed columns, no rate grant on other pages');
$short=$horizontal;$short['rows']=[['到店人数','付款人数','转化率（%）'],[40,8,20]];
$short['title']='转化率 20%';$short['summary']='';$short['blocks']=[];$short['evidence']='40人到店8人付款';
check(empty(ArtDirection::evidence([$short],$short['evidence'],1)[0]['missing']),'support count before label and percent in heading');
foreach ([[1,1,'37'],[1,2,'0'],[1,2,'36'],[1,3,'35%'],[0,2,'订单数'],[1,0,'上月']] as [$row,$col,$v]) {
    $bad=$horizontal;$bad['rows'][$row][$col]=$v;
    $result=ArtDirection::evidence([$bad],$source,1)[0];
    check(!empty($result['missing'])&&$result['rows'][1][3]==='','horizontal conversion rejects unrelated or inconsistent row '.$row.'/'.$col);
}
foreach (['周末进店120人，未成交36人。','周末进店120人次，成交36人。','周末进店120人，成交36人，另有进店50人。'] as $wrong) {
    $bad=$horizontal;$bad['evidence']=$wrong;
    check(str_contains(ArtDirection::evidence([$bad],$wrong,1)[0]['title'],'[XX]'),'do not infer a conversion for ambiguous or mismatched evidence');
}

$manual=[['title'=>'营收 [XX]','summary'=>'数据待确认','blocks'=>[],'missing'=>true],
    ['title'=>'行动','summary'=>'回访','blocks'=>['电话【待补】'],'missing'=>true,'rows'=>[['A','B'],['项目','']]]];
check(CreativeDirection::unresolvedDraft($manual,'不猜数据')===[1,2]&&!CreativeDirection::unresolvedDraft($manual,'请做待填模板'),'stop before paying for unconfirmed generated copy only');
$blocked=false;
$captions=['账号与设备','办公环境','制度与流程','资料清单'];
$old=['facts'=>'四页新人培训，包含封面','copy_stops'=>[2],'plan'=>[[],[
    'title'=>'入职准备','summary'=>'提前准备，方便入职','notes'=>'','visual'=>implode('、',$captions).'四项',
    'blocks'=>array_map(static fn($s)=>'[XX] '.$s,$captions),'rows'=>[],'missing'=>true]]];
$restored=CreativeDirection::recheck($old);
check($restored['plan'][1]['blocks']===$captions&&$old['plan'][1]['blocks']!==$captions,'restore only independently repeated captions in a historical outline without changing the stored draft');
CreativeDirection::approveDraft($restored['plan'],[2]);
$old['plan'][1]['visual']='';
check(CreativeDirection::recheck($old)['plan']===$old['plan'],'leave old unsupported amounts without cross-referenced captions for review');
$amounts=[['blocks'=>['01 kg','02 kg']]];
CreativeDirection::stripListNumbers($amounts,'比较重量');
check($amounts[0]['blocks']===['01 kg','02 kg'],'padded quantities are not structural list numbers');
$evidence=ArtDirection::evidence([['title'=>'门店数据','summary'=>'甲店数据可核实。','rows'=>[['门店','人数'],['甲店','0'],['乙店','907']]]],'甲店人数为0。',1);
CreativeDirection::omitUnsupported($evidence,'甲店人数为0。','zh-CN');
check($evidence[0]['rows']===[['门店','人数'],['甲店','0']]&&$evidence[0]['native_chart']==='table','retain verified zero and omit the unsupported row without making it a zero');
try { CreativeDirection::approveDraft($manual,[1,2]); } catch (InvalidArgumentException) { $blocked=true; }
check($blocked,'unresolved outline cannot be approved by a replay');
$manual[0]['title']='本周经营概况';$manual[1]['blocks']=['安排回访'];
CreativeDirection::approveDraft($manual,[1,2]);
check(empty($manual[0]['missing'])&&!empty($manual[1]['missing']),'confirming the headline never approves hidden blank table cells');

$flowPage=['title'=>'如何完成一次观察','summary'=>'每一步提出一个问题','blocks'=>['记录','比较','检查','反馈']];
$flow=['background'=>'#FFFFFF','notes'=>'保留原讲稿','objects'=>[
    ['object_id'=>'title','kind'=>'text','name'=>'heading','text'=>$flowPage['title'],'box'=>[64,40,1056,72],'fontSize'=>40],
    ['object_id'=>'sub','kind'=>'text','text'=>$flowPage['summary'],'box'=>[64,120,1056,48],'fontSize'=>24],
    ['object_id'=>'rule','kind'=>'shape','box'=>[90,252,1040,2],'fill'=>'#1748AD']
]];
foreach ($flowPage['blocks'] as $i=>$label) {
    $flow['objects'][]=['object_id'=>'dot'.$i,'kind'=>'shape','geometry'=>'ellipse','box'=>[90+$i*260,246,14,14],'fill'=>'#1748AD'];
    $flow['objects'][]=['object_id'=>'label'.$i,'kind'=>'text','text'=>$label,'box'=>[90+$i*260,206,240,38],'fontSize'=>17];
}
$timeline=$flow;
check(DesignDirector::rescueCopy($timeline,$flowPage,['intent'=>'sequence'])>0&&
    array_column($timeline['objects'],'object_id')===array_column($flow['objects'],'object_id')&&
    array_column($timeline['objects'],'text')===array_column($flow['objects'],'text')&&$timeline['notes']===$flow['notes']&&
    !DesignReview::signals($timeline)&&!DesignDirector::rescueCopy($timeline,$flowPage,['intent'=>'sequence']),'repair sparse timeline once and keep all identities and words');
foreach (['locked','manual_fields','group','rotation','source'] as $blocked) {
    $stay=$flow;$stay['objects'][1][$blocked]=true;$before=$stay;
    check(!DesignDirector::rescueCopy($stay,$flowPage,['intent'=>'sequence'])&&$before===$stay,'protect sequence '.$blocked);
}
$steps=$flow;$steps['objects'][2]['box']=[92,208,2,388];
foreach ([3,5,7,9] as $k=>$slot) {
    $steps['objects'][$slot]['box']=[85,204+$k*108,14,14];
    $steps['objects'][$slot+1]['box']=[120,194+$k*108,720,42];
    $steps['objects'][$slot+1]['fontSize']=28;
}
$steps['objects'][0]['fontSize']=32;
check(DesignDirector::rescueCopy($steps,$flowPage,['intent'=>'action'])>0&&!DesignReview::signals($steps),'restore hierarchy on a small action list');

$label=$steps['objects'][4]['box'];$mark=$steps['objects'][3]['box'];
check(abs($label[1]+$label[3]/2-$mark[1]-$mark[3]/2)<=1,'top-anchored native text aligns with action markers');
$relative=$funnel;
$relative['rows']=[['阶段','人数','首阶段总人数','占首阶段比例'],['进店','120','120','100%'],['成交','36','120','30%']];
$relative['blocks']=['成交率：30%','未成交84人'];
$page=ArtDirection::evidence([$relative],$source,1)[0];
check(empty($page['missing'])&&$page['blocks']===$relative['blocks'],'explicit first-stage heading and verified complement');
$reverse=$relative;
$reverse['blocks']=['84人未成交','83人未成交','84人未到店'];
$reverse['notes']='成交转化率按36÷120计算。84人为进店人数减成交人数，仅用于说明当前转化空间。';
$page=ArtDirection::evidence([$reverse],$source,1)[0];
check($page['blocks']===['84人未成交','[XX]人未成交','[XX]人未到店']&&$page['notes']===$reverse['notes'],'validate reverse complement and explicit subtraction');
$reverse['notes'].='新增收入99元。';
check(str_contains(ArtDirection::evidence([$reverse],$source,1)[0]['notes'],'[XX]元'),'verified subtraction never grants an unrelated claim');
$relative['blocks']=['未成交85人','投诉84人'];
$page=ArtDirection::evidence([$relative],$source,1)[0];
check($page['blocks']===['未成交[XX]人','投诉[XX]人'],'no reuse of complement for unrelated facts');
$relative['rows'][2][2]='119';
check(ArtDirection::evidence([$relative],$source,1)[0]['rows'][2][3]==='','reject inconsistent first-stage count');
$named=$funnel;
$named['rows']=[['指标','人数（人）','进店总人数（人）','占进店比例'],['进店',120,120,'100%'],['成交',36,120,'30%']];
$verified=ArtDirection::evidence([$named,['title'=>'其他','summary'=>'156人，30%成交']],$source,2);
check(empty($verified[0]['missing'])&&$verified[0]['rows']===$named['rows']&&$verified[1]['summary']==='[XX]人，[XX]成交',
    'named base and share identify a cohort without a specific first-column label');
foreach ([[0,2,'其他进店总人数'],[0,3,'占未进店比例'],[2,2,119]] as [$i,$j,$value]) {
    $invalid=$named;
    $invalid['rows'][$i][$j]=$value;
    check(ArtDirection::evidence([$invalid],$source,1)[0]['rows'][2][3]==='','require exact cohort denominator '.$i.'/'.$j);
}
$counts=$funnel;
$counts['rows']=[['指标','人数（人）'],['进店',120],['成交',36]];
$counts['blocks']=['30%','每10位进店顾客，约3位成交','每10位进店顾客，约4位成交'];
$sample=$source.'请展示转化率。';
$verified=ArtDirection::evidence([$counts,['title'=>'其他','summary'=>'156人，30%成交']],$sample,2);
check($verified[0]['title']===$counts['title']&&$verified[0]['rows']===$counts['rows']&&$verified[1]['summary']==='[XX]人，[XX]成交',
    'count-only table does not lose verified conversion or turn its counts into rates');
check($verified[0]['blocks']===['30%','每10位进店顾客，约3位成交','每[XX]位进店顾客，约[XX]位成交'],'only exact equivalent ratios');

$withUnit=$counts;
$withUnit['rows']=[['指标','人数'],['进店人数','120'],['成交人数','36']];
$withUnit['blocks']=['成交率：30%'];
$verified=ArtDirection::evidence([$withUnit],$sample,1)[0];
check(empty($verified['missing'])&&$verified['rows']===$withUnit['rows'],'keep native count labels with a person suffix');
$withUnit['rows'][0][1]='金额';
check(!empty(ArtDirection::evidence([$withUnit],$sample,1)[0]['missing']),'money cannot establish a headcount conversion');
$inline=['title'=>'成交率 30%','summary'=>'120人进店，36人成交','evidence'=>$source];
check(empty(ArtDirection::evidence([$inline],$sample,1)[0]['missing']),'support a numeric callout with the verified pair visible, without requiring a chart');
foreach (['120人进店，35人成交','36人进店，120人成交','进店120人','另一个项目'] as $copy) {
    $bad=['summary'=>$copy]+$inline;
    check(str_contains(ArtDirection::evidence([$bad],$sample,1)[0]['title'],'[XX]'),'no share for missing, mismatched or reversed inputs');
}
foreach (['预计进店120人，成交36人','进店120人、未成交36人','进店120人，其中成交36人次','A店进店120人，B店成交36人'] as $badSource) {
    $bad=['evidence'=>$badSource]+$inline;
    check(!empty(ArtDirection::evidence([$bad],$badSource,1)[0]['missing']),'exclude hypothetical counts, visits and mixed populations');
}

$counts['rows'][2][1]=35;
check(str_contains(ArtDirection::evidence([$counts],$sample,1)[0]['title'],'[XX]'),'mismatched count does not unlock conversion');

$sheet=['title'=>'植物观察卡','summary'=>'区分事实和推测','blocks'=>['特征','推测'],'rows'=>[['特征','推测'],['',''],['','']]];
$worksheet=ArtDirection::evidence([$sheet],'提供可填写的观察卡。',1);
check(!empty($worksheet[0]['worksheet'])&&empty($worksheet[0]['missing']),'intentionally blank handwritten worksheet is not a missing figure');
CreativeDirection::checkDraft($worksheet,'提供可填写的观察卡。');
check($worksheet[0]['blocks']===[]&&$worksheet[0]['rows']===$sheet['rows'],'keep native worksheet cells, drop only identical generated column labels');
$frame=ArtDirection::compose([],$worksheet[0],false,0,[],['intent'=>'evidence']);
$grids=array_values(array_filter($frame['slide']['objects'],static fn($o)=>$o['kind']==='table'));
check(count($grids)===1&&$grids[0]['box'][2]>1000&&$grids[0]['rows']===$sheet['rows'],'worksheet gets the full writing surface');
$badform=$sheet;$badform['rows'][1][1]='99%';
$unsafe=ArtDirection::evidence([$badform],'提供可填写的观察卡。',1)[0];
check(!empty($unsafe['missing'])&&empty($unsafe['worksheet'])&&$unsafe['rows'][1][1]==='','do not confuse a redacted invented value with an intentional blank');
check(!empty(ArtDirection::evidence([$sheet],'一份销售表。',1)[0]['missing']),'model cannot declare a worksheet without user evidence');
$seqPage=['title'=>'先收集线索','summary'=>'看清变化再判断','blocks'=>['更深了吗？','表面是干还是湿？','附近有动物吗？']];
$series=['background'=>'#f7f2e9','objects'=>[]];
foreach (CreativeDirection::copy($seqPage) as $key=>$v) {
    $n=count($series['objects']);
    $series['objects'][]=['object_id'=>$key,'kind'=>'text','name'=>$key==='title'?'heading':'','text'=>$v,
        'box'=>$n<2?[100,80+70*$n,1000,60]:[100+350*($n-2),340,300,40],'fontSize'=>$n?21:39,'color'=>'#452818'];
}
foreach ([100,450,800] as $i=>$x) array_unshift($series['objects'],['object_id'=>'disk'.$i,'kind'=>'shape','geometry'=>'ellipse','fill'=>'#FFFFFF','box'=>[$x,220,300,300]]);
$locked=$series;$locked['objects'][0]['locked']=true;$original=$locked;
check(!DesignDirector::rescueCopy($locked,$seqPage,['intent'=>'sequence'])&&$locked===$original,'no sequence change when one decoration is locked');
$original=$series;
check(DesignDirector::rescueCopy($series,$seqPage,['intent'=>'sequence'])>0&&!DesignReview::signals($series,['intent'=>'sequence']),'reflow a short series only if the candidate is better');
check(array_column($original['objects'],'text','object_id')==array_column($series['objects'],'text','object_id')&&!DesignDirector::rescueCopy($series,$seqPage,['intent'=>'sequence']),'keep copy and stabilize the second pass');

$literal='Evidence and Assumptions：把讨论变成实验';
$prompt='请制作报告。封面标题逐字使用“'.$literal.'”。第2页必须使用可编辑的原生表格。';
check(CreativeDirection::coverTitle($prompt)===$literal&&CreativeDirection::coverTitle('给我推荐一个封面标题')===null,'only explicit cover copy is binding');
$example=['slides'=>[['slide_id'=>'cover','objects'=>[['kind'=>'text','name'=>'heading','text'=>'自拟摘要']]],
    ['slide_id'=>'data','objects'=>[['kind'=>'image']]]]];
check(array_column(CreativeDirection::requirements($example,['cover','data'],$prompt),'page')===[1,2],'catch rewritten title and screenshot substituted for native cells');
$example['slides'][0]['objects'][0]['text']=$literal;
$example['slides'][1]['objects'][0]=['kind'=>'table','rows'=>[['类别','观察'],['地点','快闪店']]];
check(CreativeDirection::requirements($example,['cover','data'],$prompt)===[],'accept intact title and native data layer');
$rate=['platform_price'=>1,'tenant_price'=>2,'usage_unit_size'=>1000];
$testPolicy=['auto_review'=>true,'max_new_images'=>0,'allow_reflow'=>true,'creative_retry'=>true,'issues'=>[],
    'models'=>array_fill_keys(['vision','agent','writing','layout'],['name'=>'test','input'=>$rate,'output'=>$rate])];
$full=ModelPolicy::estimate($testPolicy,30,0);
$review=ModelPolicy::estimate($testPolicy,30,0,'resume_review');
check($review['total_user_price']>0&&$review['total_user_price']<$full['total_user_price']&&
    count($review['items'])===3,'exclude initial writing and first layout from a resumed proof quote');

use app\common\service\app\aigc_ppt\WritingBatch;
require_once "$root/app/common/service/app/aigc_ppt/WritingBatch.php";
$outline=array_map(static fn($n)=>'演示第'.$n.'节',range(1,30));
$makeRows=static fn($pages)=>array_map(static fn($n)=>['page'=>$n,'title'=>'第'.$n.'节','blocks'=>['观察','练习'],'invalid_field'=>42],$pages);
rejects(static fn()=>WritingBatch::outline(['outline'=>$outline],29),'reject surplus outline titles');
$batch=WritingBatch::outline(['outline'=>$outline],30);
check(WritingBatch::next($batch)===range(1,8),'start with a bounded writing batch');
WritingBatch::absorb($batch,['plan'=>$makeRows([8,7,6,5,3,3,2,1,10])]);
check(WritingBatch::next($batch)===[3,4]&&count($batch['pages'])===6,'retry only conflicting or missing page numbers');
check(array_keys(WritingBatch::previous($batch))===[7,8],'pass just two previous rows to the writer');
$broken=$batch;
WritingBatch::absorb($broken,['plan'=>[]]);
rejects(static fn()=>WritingBatch::next($broken),'stop after two responses missing the same page');
WritingBatch::absorb($batch,['plan'=>array_merge([['page'=>1,'title'=>'覆盖']],$makeRows([4,3]))]);
check($batch['pages'][1]['title']==='第1节'&&!isset($batch['pages'][1]['invalid_field']),'no overwrites or undeclared fields');
foreach ([range(9,16),range(17,24),range(25,30)] as $part) {
    $batch=json_decode(Deck::encode($batch),true,64,JSON_THROW_ON_ERROR);
    check(WritingBatch::next($batch)===$part,'checkpoint preserves absolute page ordering');
    WritingBatch::absorb($batch,['plan'=>$makeRows(array_reverse($part))]);
}
check(WritingBatch::next($batch)===[]&&array_keys($batch['pages'])===range(1,30)&&count($batch['receipts'])===5,'complete all 30 pages once');
rejects(static function() use($batch){ WritingBatch::absorb($batch,[]); },'do not accept stale writes after completion');
check(ModelPolicy::estimate($testPolicy+['page_batches'=>true],30,0)['total_user_price']>$full['total_user_price'],'include outline and repeated input in long deck estimate');

$proofTask=['agenda'=>['checks'=>[4,5,6,1,2,3,7,8,9]],'proof_offset'=>6,
    'audits'=>[['stage'=>'verify','pages'=>[4]],['stage'=>'proof','pages'=>[1,2,3]]]];
VisualCheck::reopen($proofTask);
check($proofTask['proof_offset']===3&&$proofTask['agenda']['checks']===[1,2,3,7,8,9,4,5,6],'preserve completed proof, queue receipt gaps after remaining pages');
$again=$proofTask;
VisualCheck::reopen($again);
check($again===$proofTask,'repeated reconciliation cannot expand the work');
check(!VisualCheck::retryOpinion($again,[4,5,6],6,1),'no third bill for an invalid opinion');
check(VisualCheck::retryOpinion($again,[7,8,9],3,1)&&!VisualCheck::retryOpinion($again,[7,8,9],3,1),'one read-only fallback per invalid proof');
check(VisualCheck::access(['objects'=>[['locked'=>true,'manual_fields'=>['locked']],[]]])==='read','inspect a lock without authorizing changes');
check(VisualCheck::access(['objects'=>[['locked'=>true,'manual_fields'=>['text']]]])==='skip','never upload newly edited copy');
check(VisualCheck::access(['objects'=>[[]]])==='revise','unlocked draft stays eligible');

$stores='上周东店120人进店36人成交，南店180人进店27人成交。两店成交率用各自进店人数作分母。';
$byStore=['title'=>'两店成交率','summary'=>'同一口径下，成交率相差15个百分点','evidence'=>$stores,
    'blocks'=>['东店：36÷120＝30%','南店：15%','东店成交率高15个百分点','第三步：成交人数÷进店人数×100%'],
    'rows'=>[['门店','进店人数','成交人数','成交率'],['东店','120人','36人','30%'],['南店','180人','27人','15%']]];
$verified=ArtDirection::evidence([$byStore,['title'=>'投诉率30%','evidence'=>$stores]],$stores,2);
check(empty($verified[0]['missing'])&&$verified[0]['rows']===$byStore['rows']&&$verified[0]['blocks']===$byStore['blocks']
    &&$verified[1]['title']==='投诉率[XX]','row-specific rates, exact division, formula and point gap with no cross-page grant');
$single=['title'=>'答案：南店成交率','summary'=>'27 ÷ 180 = 15%','blocks'=>['南店成交率：15%'],'evidence'=>mb_substr($stores,mb_strpos($stores,'南店'))];
check(empty(ArtDirection::evidence([$single],$stores,1)[0]['missing']),'a literal subset retains its own answer and denominator');
$bad=$byStore;
$bad['blocks']=['南店成交率30%','东店比南店低15个百分点','西店：30%','南店：36÷120＝30%','客流增加15个百分点','本月目标100%'];
$bad['summary']='两店相差15%';
$bad['rows'][2][1]='120人';
$result=ArtDirection::evidence([$bad],$stores,1)[0];
check($result['rows'][2][3]===''&&str_contains($result['summary'],'[XX]')&&
    count(array_filter($result['blocks'],static fn($s)=>str_contains($s,'[XX]')))===6,'fail closed on swapped denominators, direction, unrelated percentages and wrong units');
foreach (['','预计东店120人进店36人成交，南店180人进店27人成交。',$stores.'东店150人进店45人成交。',
    '上周东店120人进店36人未成交，南店180人进店27人成交。','上周东店0人进店0人成交，南店180人进店27人成交。'] as $given) {
    $bad=$byStore;
    $bad['evidence']=$given;
    check(ArtDirection::evidence([$bad],$given,1)[0]['rows'][1][3]==='','no rates on missing, projected, repeated, negated or zero-base quotes');
}
$swapped=['title'=>'转化率','evidence'=>'甲组到访50人，下单5人；乙组到访40人，下单0人。',
    'rows'=>[['组别','下单人数','到访人数','转化率（%）'],['甲组','5','50','10'],['乙组','0','40','0']]];
check(empty(ArtDirection::evidence([$swapped],$swapped['evidence'],1)[0]['missing']),'alternate terms and column order with zero purchasers');

$full='用工作坊看客流、练习改进动作。'.$stores.'不编造其他业绩。';
$actual=['title'=>'两店数据与成交率表','summary'=>'东店成交率30%，南店成交率15%，相差15个百分点。','evidence'=>$stores,
    'blocks'=>['东店：30%','南店：15%','相差15个百分点'],'rows'=>$byStore['rows']];
$answers=['title'=>'答案：东店成交率','summary'=>'东店上周成交率为30%。','evidence'=>'上周东店120人进店36人成交',
    'blocks'=>['36÷120＝30%','成交率：30%','分母是东店120名进店顾客']];
$written=ArtDirection::evidence([$actual,$answers],$full,2);
CreativeDirection::checkDraft($written,$full);
check($written[0]['summary']===$actual['summary']&&$written[0]['rows']===$actual['rows']&&
    empty($written[1]['missing'])&&$written[1]['blocks']===$answers['blocks']&&!CreativeDirection::unresolvedDraft($written,$full),
    'do not swallow punctuation into a group name and verify compound rate statements from the complete request');
$stopped=$actual;
$stopped['missing']=true;
$stopped['summary']='东店成交率[XX]，南店成交率[XX]，相差[XX]。';
$stopped['rows'][1][3]='';
$stopped['blocks']=['东店：[XX]','南店：15%','相差[XX]'];
$ctx=['plan'=>[$stopped],'copy_stops'=>[1],'facts'=>$full];
$view=CreativeDirection::recheck($ctx);
check($view['plan'][0]['rows']===$actual['rows']&&$view['plan'][0]['summary']===$actual['summary']&&
    $view['plan'][0]['blocks']===$actual['blocks']&&!empty($view['plan'][0]['recalculated'])&&empty($view['plan'][0]['missing'])
    &&$ctx['plan'][0]['rows'][1][3]==='','read-only recovery of an unapproved, previously blocked draft');
foreach ([$ctx['plan'],[],[['recalculated'=>true,'rows'=>[]]]] as $old) {
    try { CreativeDirection::recheck($ctx,$old); check(false,'must refresh after recomputation'); }
    catch (InvalidArgumentException $e) { check(str_contains($e->getMessage(),'刷新'),'stale or forged approval cannot restore a hidden table'); }
}
check(CreativeDirection::recheck($ctx,$view['plan'])===$view,'approval recomputes the displayed values from owned facts');
foreach ([['active_update'=>true],['replan'=>true],['facts'=>'模板。'.$full],['facts'=>'数据来源不明']] as $override)
    check(CreativeDirection::recheck($override+$ctx)===($override+$ctx),'never replace a manual change or intentional gap');
$ambiguous=$stopped;
$ambiguous['blocks']=['投诉率[XX]','东店比南店低[XX]','南店：36÷120＝[XX]','东店本月成交率为[XX]'];
$unsafe=CreativeDirection::recheck(['plan'=>[$ambiguous]]+$ctx);
check(!empty($unsafe['plan'][0]['missing'])&&$unsafe['plan'][0]['blocks']===$ambiguous['blocks'],'reject unrelated KPI, date, polarity and denominator');

$peer=['title'=>'南店成交率','summary'=>'南店上周成交率为15%。','evidence'=>'南店180人进店27人成交'];
check(empty(ArtDirection::evidence([$peer],$full,1)[0]['missing']),'carry a leading period over adjacent verified list members');
foreach (['。','，上月','，换一家店。'] as $boundary) {
    $separate=str_replace('，南店',$boundary.'南店',$full);
    check(!empty(ArtDirection::evidence([$peer],$separate,1)[0]['missing']),'never carry a period to another observation');
}

require_once "$root/app/common/service/app/aigc_ppt/StudioWorker.php";
$step=static function(string $method,array $run,array &$state): string {
    $worker=new ReflectionMethod(\app\common\service\app\aigc_ppt\StudioWorker::class,$method);
    return $worker->invokeArgs(null,[['revision'=>5,'document'=>['slides'=>[['slide_id'=>'front','objects'=>[]],['slide_id'=>'back','objects'=>[]]]]],$run,&$state]);
};
$sample=['agenda'=>['version'=>2,'review_notes'=>['front'=>'recheck']],'generated'=>['front','back'],'proof_started'=>time()-310];
$policy=['policy'=>['review_seconds'=>300,'page_batches'=>true]];
$verify=['draft_review'=>['numbers'=>[1],'revision'=>4],'reflow'=>['back']]+$sample;
check($step('proof',['state'=>'verify']+$policy,$verify)==='done'&&empty($verify['accepted'])&&
    array_values($verify['pending_verification'])===[1]&&$verify['agenda']['deferred']===[2],'actual verification timeout preserves the old draft and both reasons');
$near=['proof_started'=>time()-285,'reflow'=>['front','back']]+$sample;
check($step('reflow',['state'=>'reflow']+$policy,$near)==='done'&&$near['agenda']['deferred']===[1,2]&&!isset($near['accepted']),'do not buy an extra candidate with insufficient time to compare it');

$legacyInterrupted=['generated'=>['first','second'],'reflow'=>['second','unknown']];
VisualCheck::interrupt($legacyInterrupted);
check(!isset($legacyInterrupted['agenda'])&&array_values($legacyInterrupted['pending_verification'])===[2],
    'interrupted legacy comparisons remain visible without creating a planner');
$unsupported=['proof_started'=>time(),'reflow'=>['front']]+$sample;
check($step('reflow',['state'=>'reflow']+$policy,$unsupported)==='done'&&array_values($unsupported['pending_verification'])===[1]&&empty($unsupported['accepted']),
    'a slide without eligible bindings cannot produce a successful comparison');
$staleReview=['proof_started'=>time(),'draft_review'=>['numbers'=>[2],'revision'=>4]]+$sample;
check($step('proof',['state'=>'verify']+$policy,$staleReview)==='done'&&array_values($staleReview['pending_verification'])===[2]&&empty($staleReview['accepted']),
    'do not apply or sign off an obsolete visual comparison');
