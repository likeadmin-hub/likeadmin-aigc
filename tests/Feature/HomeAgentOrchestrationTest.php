<?php
declare(strict_types=1);

use app\common\service\agent\{AgentPilot,CreativeAccess,CreativeOrder,PlanRevision,TaskPlanner,TurnDecision,TurnInput};
use app\common\service\app\aigc_llm\agent\{AgentDecisionFunctions,AgentPresentation,AgentTurn,CreativeDelivery,CreativeFlow,CreativeToolRegistry};

require dirname(__DIR__,2).'/vendor/autoload.php';
function assertOrder(bool $value,string $why): void {
    if (!$value) throw new RuntimeException($why);
}
function rejectOrder(Closure $fn): void {
    try { $fn(); } catch (InvalidArgumentException) {return;}
    throw new RuntimeException('Unexpected admission');
}

$prefs=['_task_mode'=>'pilot','_decision_version'=>18,'_ppt_client'=>true,'mode'=>'auto'];
assertOrder(AgentPilot::orchestrated($prefs) && !AgentPilot::orchestrated(['_decision_version'=>17]+$prefs)
    && !AgentPilot::orchestrated(['_workspace'=>['app'=>'aigc_canvas']]+$prefs),'pilot gate');
$brief='帮我策划一家咖啡店的开业活动，设计品牌 Logo、开业海报、宣传视频、两条社交文案，再整理成一份招商 PPT。';
foreach ([
    $brief=>['logo','poster','video','copy','slides'],
    '帮我想一个品牌名字，再设计一个 Logo，再用 Logo 做一张开业海报，再用海报制作5秒展示视频，另写两条社交文案'=>['name','logo','poster','video','copy'],
    '我需要一张竖版海报和一条宣传视频以及两条社交文案'=>['poster','video','copy'],
    '选 B。制作一张 3:4 竖版主视觉海报，再用海报制作一条 15 秒视频，另写两条小红书文案。海报和视频用同一个产品主视觉。'=>['poster','video','copy'],
    '请为云汀书屋设计一张竖版主视觉，基于这张主视觉做一张开业海报，用同一张主视觉制作 15 秒视频，写两条小红书文案。'=>['poster','poster','video','copy'],
    '用同一张图做海报和 15 秒视频。'=>['poster','video'],
    '先做一张主视觉，再制作海报和宣传片，海报和视频都沿用第一张主视觉。'=>['poster','poster','video'],
    '生成一张海报。视频下次再考虑。'=>['poster'],
    '设计一张海报、15 秒视频、两条小红书文案，海报和视频共用同一个主视觉。'=>['poster','video','copy'],
    '生成两张海报，不要视频，先不做 PPT'=>['poster'],
    '帮我写一份制作海报的教程'=>[],
    '做一个海报或者一条视频'=>[],
    '请给我一个开店建议'=>[],
    'Create a poster and a video'=>['poster','video'],
    '只写视频脚本，不要制作视频'=>[],
    '生成一张视频封面，沿用同一品牌名'=>['cover'],
] as $text=>$target) {
    $actual=CreativeOrder::requested($text,true);
    assertOrder(array_column($actual,'kind')===$target,$text.' '.json_encode($actual,JSON_UNESCAPED_UNICODE));
}
CreativeDelivery::capture($prefs,$brief);
assertOrder($prefs['_deliverables'][3]['count']===2,'two copies');
$run=['status'=>'success','content'=>$brief,'id'=>1,'tenant_id'=>1,'user_id'=>1,'preferences'=>$prefs];
$review=CreativeDelivery::review($run,$prefs,null,[],[],[]);
assertOrder($review['phase']==='incomplete' && array_sum(array_column($review['items'],'received'))===0,'empty claims are not a delivery');
foreach (['先给我方案，不要生成','不要调用工具','先看报价','我只想咨询'] as $limit) {
    $copy=$prefs;
    CreativeDelivery::capture($copy,$brief.$limit);
    assertOrder(CreativeDelivery::review($run,$copy,null,[],[],[])===null,'premature delivery '. $limit);
}
$policy=CreativeAccess::policy(TurnInput::fromEvents($brief,null,''),true,false,'',false,null,'',$prefs['_deliverables'],true);
assertOrder(!$policy->authorized('制作开业海报','aigc_image') && !$policy->authorized('宣传视频','aigc_video'),'inherited noun authorized spending');
foreach (['先看方案','不生成','不调用工具','请勿提交任务','这只是举例','如果便宜的话','报价后再说','等我确认'] as $limit) {
    $policy=CreativeAccess::policy(TurnInput::fromEvents($limit.'，请直接生成一张产品海报',null,''),true,false,'',false,null,'',[],true);
    assertOrder(!$policy->authorized('请直接生成一张产品海报','aigc_image'),'authority '.$limit);
}
echo "PASS shared verbs, five deliverables, independent copy and no expansion of billing authority\n";
$request='/brand-kit 为这家社区书屋确定品牌名“云汀书屋”，用一句话解释名称，再设计一枚方形 Logo。图形是深青色单线条的纸船从米白色的书页里升起，极简，不要在图里写字。请给出名称说明和一张图的制作方案，等我确认再生成。';
$ordered=CreativeDelivery::targets($request,true);
assertOrder(array_column($ordered,'kind')===['name','logo'],'deliver the explanation exactly once');
assertOrder(array_column(CreativeDelivery::targets('先想一个品牌名，然后解释名称，再设计一个 Logo',true),'kind')===['name','logo'],'explanation belongs with name');
assertOrder(array_column(CreativeDelivery::targets('设计一个 Logo，沿用原来的名字，不用解释名称。',true),'kind')===['logo'],'given name is not an order');
$policy=CreativeAccess::policy(TurnInput::fromEvents($request,null,''),true,false,'',false,null,'',$ordered,true);
assertOrder($policy->needsWriting() && $policy->stageLimits()===['aigc_image'=>1],'a project goal cannot expand this turn');
assertOrder(CreativeToolRegistry::planned($run,$policy,[])===[],'no future task in native menu');
$offer=['aigc_image'=>['label'=>'图片','fields'=>['prompt'=>'string'],'required'=>['prompt']]];
$offer['aigc_image']['fields']+=['ratio'=>['1:1','9:16'],'quality'=>['1k','2k']];
$offer['aigc_image']['selected']=['ratio'=>'1:1','quality'=>'1k'];
$decision=new TurnDecision($offer,followups:['aigc_image'],policy:$policy,explainSelections:true);
$functions=AgentDecisionFunctions::forTurn($decision,false,false);
$schema=array_column($functions->schemas(),'function');
assertOrder($functions->requiresChoice && array_column($schema,'name')===['draft_aigc_image','ask_for_detail'],'explicit confirmation gets a real proposal or clarification');
foreach (['只给文字方向，设计一个 Logo，等我确认再生成','设计一个 Logo，不用保存方案，等我确认再生成','设计一个 Logo，先给建议','如果我请你设计一个 Logo，等我确认再生成呢？'] as $soft) {
    $advice=CreativeAccess::policy(TurnInput::fromEvents($soft,null,''),true,false,'',false,null,'',CreativeDelivery::targets($soft,true),true);
    assertOrder($advice->reviewTool()===null,'forced draft on '.$soft);
}
$draft=array_column($schema,'parameters','name')['draft_aigc_image'];
assertOrder(in_array('writing',$draft['required'],true),'native draft must return independent name');
$bad=['action'=>'draft','tool'=>'aigc_image','title'=>'云汀书屋标志','parameters'=>(object)['prompt'=>'书页与纸船']];
rejectOrder(fn()=>$decision->accept((object)$bad));
$good=$bad+['writing'=>[(object)['kind'=>'name','text'=>'云汀书屋，寓意让人像小船一样靠岸休息。']]];
assertOrder($decision->accept((object)$good)['writing'][0]['kind']==='name','real copy can ship with the first draft');
$wire=static fn(array $spec)=>['finish_reason'=>'tool_calls','tool_calls'=>[['id'=>'p','type'=>'function',
    'function'=>['name'=>'draft_aigc_image','arguments'=>json_encode(['title'=>'标志','parameters'=>$spec+['prompt'=>'纸船'],'writing'=>$good['writing']])]]]];
assertOrder($functions->decode($decision,$wire(['ratio'=>'1:1','quality'=>'1k']))['action']==='draft','exact preview echo');
foreach ([['ratio'=>'9:16'],['quality'=>'2k'],['model_id'=>'free'],['quantity'=>9],['quality'=>['1k']]] as $conflict) {
    rejectOrder(fn()=>$functions->decode($decision,$wire($conflict)));
}
$extra=[['tool_code'=>'aigc_image','title'=>'额外海报','instruction'=>'根据项目记录加一张海报']];
rejectOrder(fn()=>$decision->accept((object)($good+['then'=>[(object)$extra[0]]])));
rejectOrder(fn()=>CreativeOrder::assertStages($policy->stageLimits(),'',$extra));
rejectOrder(fn()=>CreativeOrder::assertStages(['aigc_image'=>1,'aigc_video'=>1],'aigc_image',$extra));
CreativeOrder::assertStages(['aigc_image'=>2],'aigc_image',$extra);
assertOrder(CreativeOrder::stageLimits('自行规划整套物料，先做一张海报',$ordered)===null,'do not constrain an open project');
// The previous turn discussed a poster, video and two posts. A selection
// with "only" cannot revive those tasks or infer consent from that history.
foreach ([
    '选 B。现在只做一张 3:4 的竖版主视觉海报，沿用刚才说的书签和亲子共读方向，标题“把周末折进书里”。先给可确认的制作方案，等我确认再生成。',
    '选 B。先只要一张海报，视频之后再说。等我确认再生成。',
    '本轮仅生成一张图，参考之前的宣传片。等我确认后再生成。',
    'Only create one poster. After I confirm.',
    '本轮只做一张海报，宣传片下次再考虑，等我确认后再生成。',
    'Only create one poster. Wait for me. After I confirm.'
] as $limited) {
    $targets=CreativeDelivery::targets($limited,true);
    $one=CreativeAccess::policy(TurnInput::fromEvents($limited,null,''),true,false,'',false,null,'',$targets,true);
    assertOrder($one->restrictedOutputs()===['aigc_image'=>1] && $one->reviewTool()==='aigc_image','narrow selection '.$limited);
    assertOrder(!$one->canSubmit() && !$one->offers('document') && !$one->offers('aigc_video'),'not an order for another tool');
    $menu=new TurnDecision($offer,followups:['aigc_video','document'],policy:$one);
    $steps=AgentDecisionFunctions::forTurn($menu,false,false);
    assertOrder($steps->requiresChoice && array_column(array_column($steps->schemas(),'function'),'name')===['draft_aigc_image','ask_for_detail'],'native scope');
    rejectOrder(fn()=>$menu->accept((object)['action'=>'draft','tool'=>'aigc_image','title'=>'主视觉','parameters'=>(object)['prompt'=>'亲子共读'],
        'then'=>[(object)['tool_code'=>'aigc_video','title'=>'视频','instruction'=>'使用首图']]]));
}
assertOrder(!CreativeOrder::restricted('不要只做一张海报，视频也要。'),'negation is not a restriction');
assertOrder(!CreativeOrder::restricted('画面写“只做一张海报”'),'no restrictions from quoted copy');
assertOrder(CreativeOrder::order('现在只做一张海报')===null,'a narrowed checklist never rewrites a payment citation');
echo "PASS scoped planning, name explanation, native and JSON admission, separate stage bounds\n";
$launch='选 B。制作一张 3:4 竖版主视觉海报，再用海报制作一条 15 秒视频，另写两条小红书文案。海报和视频用同一个产品主视觉。';
$targets=CreativeOrder::requested($launch,true);
assertOrder(array_column($targets,'count')===[1,1,2],'shared visual duplicated an order');
$next=[['tool_code'=>'aigc_video','title'=>'纸船视频','requires'=>[]]];
$linked=CreativeFlow::linkPoster($launch,$targets,'aigc_image',$next);
assertOrder($linked[0]['requires']===[1],'forgot explicit poster reference');
assertOrder(CreativeFlow::linkPoster('制作一张海报，独立做一个视频',$targets,'aigc_image',$next)===$next,'overrode independent source');
assertOrder(CreativeFlow::linkPoster('制作一张海报，不要用海报制作视频',$targets,'aigc_image',$next)===$next,'negative');
assertOrder(CreativeFlow::linkPoster('制作一张海报，画面标注“用海报制作视频”',$targets,'aigc_image',$next)===$next,'quoted label as command');
$afterWord=[['tool_code'=>'document','title'=>'背景说明'],['tool_code'=>'aigc_video','title'=>'纸船视频']];
assertOrder(CreativeFlow::linkPoster($launch,$targets,'aigc_image',$afterWord)[1]['requires']===[2,1],'lost text dependency');
$wrong=[['tool_code'=>'aigc_image','title'=>'发布海报'],['tool_code'=>'aigc_video','title'=>'开业短片','requires'=>[1]]];
rejectOrder(fn()=>CreativeFlow::linkPoster($launch,$targets,'aigc_image',$wrong));
assertOrder(CreativeOrder::stageLimits('生成一张产品海报，视频之后再说。',CreativeOrder::requested('生成一张产品海报，视频之后再说。',true))===['aigc_image'=>1],'deferred tool still available');
echo "PASS single shared visual, spaced quantities, explicit user dependency and conflict checks\n";
$catalog=CreativeToolRegistry::codes();
assertOrder(count(array_unique($catalog))===9 && CreativeToolRegistry::direct()===['aigc_image','aigc_video','aigc_music'],'inventory');
foreach ($catalog as $code) {
    $row=CreativeToolRegistry::definition($code);
    assertOrder($row['code']===$code && $row['inputs'] && $row['output'] && $row['action'] && $row['receipt'] && $row['billing'] && $row['retry'],'incomplete adapter');
}
rejectOrder(fn()=>CreativeToolRegistry::definition('arbitrary'));
$stages=[];
for ($i=2;$i<=8;++$i) {
    $stages[]=['tool_code'=>$i===8?'presentation':($i===7?'aigc_video':'document'),'title'=>'第'.$i.'项','instruction'=>'使用指定的作品',
        'requires'=>match($i){2=>[],3=>[1,2],7=>[1],8=>[1,3,6],default=>[$i-1]}];
}
$accepted=TaskPlanner::continuations($stages,$catalog,true,1,true);
rejectOrder(fn()=>TaskPlanner::continuations($stages,$catalog,true));
rejectOrder(fn()=>TaskPlanner::continuations([...$stages,$stages[1]],$catalog,true,1,true));
rejectOrder(fn()=>TaskPlanner::continuations([['tool_code'=>'presentation']+$stages[0],$stages[1]],$catalog,true,1,true));
foreach ([[0],[2],[11],[1,1],['1'],[-1],['file_id'=>1],null,true] as $bad) {
    rejectOrder(fn()=>TaskPlanner::continuations([['requires'=>$bad]+$stages[0]],$catalog,true,1,true));
}
$state=['first'=>'aigc_image','original'=>$accepted,'active'=>null,'completed'=>[],'pending'=>$accepted,'extended'=>true,'receipts'=>[],'state'=>'planned'];
assertOrder(TaskPlanner::advance($state,[])['state']==='needs_input','unproven output');
for ($i=1;$i<=7;++$i) {
    $state=TaskPlanner::advance($state,[100+$i]);
    $view=CreativeFlow::view($run,$state)['roadmap'];
    assertOrder(TaskPlanner::progress($state)===['completed'=>$i,'current'=>$i+1,'total'=>8],'progress '.$i);
    assertOrder($view[$i-1]['state']==='completed' && $view[$i-1]['artifact_ids']===[100+$i],'receipt '.$i);
    assertOrder($state['input_ids']===array_map(fn($n)=>100+$n,$stages[$i-1]['requires']),'input scope '.$i);
    if ($i===1) {
        $edit='停止后续';
        $stop=PlanRevision::apply(['revision_from'=>strlen($brief)]+$state,$brief.$edit,['action'=>'reply','replace'=>$edit],$catalog);
        assertOrder(TaskPlanner::progress($stop)['completed']===1 && TaskPlanner::progress($stop)['total']===1,'stop forgot original');
    }
}
$prefs['_sequence']=$state;
assertOrder(AgentPresentation::terminal($prefs) && !AgentPresentation::terminal(['_pilot_limit'=>1]+$prefs),'terminal authority');
assertOrder(AgentTurn::counts(AgentPresentation::deckRequest('生成2张图片，然后整理成 5 页 PPT',$prefs))===[5,null],'duplicate artwork');
assertOrder(AgentTurn::counts(AgentPresentation::deckRequest('生成2张图片，最后做 6 页 PPT，配图 1 张',$prefs))===[6,1],'wrong illustration cap');
$studio=['state'=>'delivered','revision'=>3,'verified_revision'=>2];
$review=CreativeDelivery::review($run,$prefs,null,[],[],[],$studio);
assertOrder($review['phase']==='pending' && !$review['completed'],'stale deck accepted');
$studio['verified_revision']=3;
$review=CreativeDelivery::review($run,$prefs,null,[],[],[],$studio);
assertOrder($review['phase']==='incomplete' && $review['completed']===1 && end($review['items'])['received']===1,'missing works hidden by deck');
echo "PASS nine registered capabilities, eight-stage graph, independent node, fan-in, stop, separate deck limits and verified revision\n";
